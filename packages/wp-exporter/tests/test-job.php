<?php
/**
 * Tests of an export's temporary folder (class-wge-exporter-job.php) without WordPress: the few
 * WordPress functions it calls are stood in for below, as WordPress 6.0 to 7.2 do them. From the review
 * of 2026-12-11:
 *   - what is kept in the folder cannot be served by a web server that does not read .htaccess: each file
 *     is a .php that stops at once, read back without its first line;
 *   - a folder that is already there (a link planted at its name) is refused, never written into;
 *   - deactivating or deleting the plugin removes this site's jobs only: another site's job, or one of an
 *     older version of the plugin that no list here names, is removed for its age only.
 * From its second round:
 *   - what is kept is sealed (a server that serves the .php files as they are gives nothing of them): read
 *     back as written, refused when changed on disk or moved to another name, and a job without its key
 *     is not taken;
 *   - the zip: a job with a file it did not write, or larger than the zip may be, is refused before
 *     anything is sent; the zip holds every file as written; a file changed on disk leaves it without its
 *     end.
 * From its third round:
 *   - a sealed file's records swapped, cut at a record's end, cut to the first, or one twice, and an
 *     empty file cut of its records, are refused; a plan that cannot be read is an error.
 *
 * Run with PHP 7.4 and 8.3 (run-wp.sh does): php test-job.php. With WGE_TEST_SODIUM_COMPAT set to
 * WordPress's sodium_compat/autoload.php and PHP's own functions disabled, the same with sodium_compat.
 *
 * @package WGE_Exporter
 */

// phpcs:disable

define( 'ABSPATH', sys_get_temp_dir() . '/wge-job-test-' . bin2hex( random_bytes( 4 ) ) . '/wp/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'HOUR_IN_SECONDS', 3600 );
$GLOBALS['wge_test'] = array( 'options' => array(), 'temp' => WP_CONTENT_DIR . '/', 'id' => null, 'user' => 1 );
mkdir( WP_CONTENT_DIR, 0755, true );

class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
}
function is_wp_error( $v ) {
	return $v instanceof WP_Error;
}
function get_temp_dir() {
	return $GLOBALS['wge_test']['temp'];
}
function untrailingslashit( $s ) {
	return rtrim( $s, '/\\' );
}
function trailingslashit( $s ) {
	return untrailingslashit( $s ) . '/';
}
function wp_is_writable( $p ) {
	return is_writable( $p );
}
function wp_normalize_path( $p ) {
	return str_replace( '\\', '/', $p );
}
function get_current_user_id() {
	return $GLOBALS['wge_test']['user'];
}
function get_current_blog_id() {
	return 1;
}
function wp_generate_password( $length = 12, $special = true, $extra = false ) {
	if ( null !== $GLOBALS['wge_test']['id'] ) {
		return $GLOBALS['wge_test']['id'];
	}
	return substr( bin2hex( random_bytes( $length ) ), 0, $length );
}
function wp_hash( $data, $scheme = 'auth' ) {
	return hash_hmac( 'md5', $data, 'wge-job-test-salt' );
}
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['wge_test']['options'] ) ? $GLOBALS['wge_test']['options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['wge_test']['options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['wge_test']['options'][ $name ] );
	return true;
}
function wp_json_encode( $v, $flags = 0 ) {
	return json_encode( $v, $flags );
}
// WordPress's wp_mkdir_p(): makes the folders with the parent's mode, and says true for a folder (or a
// link to one) that is already there.
function wp_mkdir_p( $target ) {
	$target = str_replace( '//', '/', $target );
	if ( file_exists( $target ) ) {
		return @is_dir( $target );
	}
	$parent = dirname( $target );
	while ( '.' !== $parent && ! is_dir( $parent ) && dirname( $parent ) !== $parent ) {
		$parent = dirname( $parent );
	}
	$perms = ( $stat = @stat( $parent ) ) ? $stat['mode'] & 07777 : 0777;
	if ( @mkdir( $target, $perms, true ) ) {
		if ( ( $perms & ~umask() ) !== $perms ) {
			@chmod( $target, $perms );
		}
		return true;
	}
	return false;
}
function wp_next_scheduled( $hook ) {
	return false;
}
function wp_schedule_event( $t, $r, $h ) {
	return true;
}
function wp_clear_scheduled_hook( $h ) {
	return 0;
}

// The compat run (run-wp.sh): PHP's sodium functions disabled, WordPress's sodium_compat in their place.
if ( getenv( 'WGE_TEST_SODIUM_COMPAT' ) && ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) {
	require getenv( 'WGE_TEST_SODIUM_COMPAT' );
}

require __DIR__ . '/../includes/class-wge-exporter-job.php';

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
function files_in( $dir ) {
	$out = array();
	if ( ! is_dir( $dir ) ) {
		return $out;
	}
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $items as $item ) {
		if ( $item->isFile() ) {
			$out[] = $item->getPathname();
		}
	}
	return $out;
}

// ------------------------------------------------------------ what is kept cannot be served

$job = WGE_Exporter_Job::create( array( 'pages' => array() ) );
check( $job instanceof WGE_Exporter_Job, 'a job is made in wp-content when that is the temporary folder' );
$job->write( 'content/wxr-001.xml', '<rss>visitor@example.com 192.0.2.10</rss>' );
$job->write( 'pages/front-1280.json', '{"version":1}' );
$served = array();
foreach ( files_in( $job->dir ) as $path ) {
	$name  = substr( $path, strlen( $job->dir ) + 1 );
	$bytes = (string) file_get_contents( $path );
	// What a server that runs PHP gives for it is nothing; what one that does not gives is the file. A
	// .htaccess is read by Apache only, and only where it may be.
	if ( '.htaccess' === $name ) {
		continue;
	}
	if ( '.php' !== substr( $name, -4 ) || 0 !== strpos( $bytes, '<?php exit;' ) ) {
		$served[] = $name;
	}
}
check( array() === $served, 'every file of a job is a .php that stops at once: served as they are: ' . implode( ', ', $served ) );
check( method_exists( $job, 'read' ) && '<rss>visitor@example.com 192.0.2.10</rss>' === $job->read( 'content/wxr-001.xml' ), 'a file is read back as it was written' );
// A file kept, run as PHP, gives nothing, and what follows its first line is not even parsed (a WXR's
// "<?xml", a post's own "<?php").
$job->write( 'content/wxr-002.xml', "<?xml version=\"1.0\"?>\n<?php echo 'ran'; ?>\n<rss>visitor@example.com</rss>" );
$run = shell_exec( escapeshellarg( PHP_BINARY ) . ' -d short_open_tag=1 -d display_errors=1 ' . escapeshellarg( $job->path( 'content/wxr-002.xml' ) ) . ' 2>&1' );
check( '' === (string) $run, 'a kept file run as PHP gives nothing: ' . substr( (string) $run, 0, 120 ) );
$state = method_exists( 'WGE_Exporter_Job', 'load' ) ? WGE_Exporter_Job::load( $job->id ) : null;
check( null !== $state && array() === $state->state['pages'], 'the state is read back' );
WGE_Exporter_Job::remove( $job->id );
check( ! file_exists( $job->dir ), 'a job is removed' );

// ------------------------------------------------------------ a folder already there is refused

$GLOBALS['wge_test']['temp'] = sys_get_temp_dir() . '/wge-job-test-tmp-' . bin2hex( random_bytes( 4 ) ) . '/';
mkdir( $GLOBALS['wge_test']['temp'], 01777, true );
$GLOBALS['wge_test']['id'] = 'abcdefghijklmnopqrstuvwxyz012345';
$first = WGE_Exporter_Job::create( array( 'pages' => array() ) );
$name  = $first->dir;
WGE_Exporter_Job::remove( $first->id );
$elsewhere = sys_get_temp_dir() . '/wge-job-test-elsewhere-' . bin2hex( random_bytes( 4 ) );
mkdir( $elsewhere, 0777 );
symlink( $elsewhere, $name );
$second = WGE_Exporter_Job::create( array( 'pages' => array() ) );
check( is_wp_error( $second ), 'a job whose folder is already there (a link) is refused' );
check( array() === files_in( $elsewhere ), 'nothing is written where a planted link points: ' . implode( ', ', files_in( $elsewhere ) ) );
@unlink( $name );
$GLOBALS['wge_test']['id'] = null;
$third = WGE_Exporter_Job::create( array( 'pages' => array() ) );
clearstatcache();
check( ! is_wp_error( $third ) && 0700 === ( fileperms( $third->dir ) & 07777 ), 'a job\'s folder is 700 in a folder of 1777' );

// ------------------------------------------------------------ another site's jobs are kept

$base  = WGE_Exporter_Job::base();
$other = array(
	$base . '/wge-export-0ther0site0job0abcdefghijklmnopq',          // another site, an older version
	$base . '/wge-export-0123456789ab-0ther0site0job0abcdefghijklm',  // another site, this version
);
foreach ( $other as $dir ) {
	mkdir( $dir, 0700 );
	file_put_contents( $dir . '/export.zip.php', 'x' );
}
$old = $base . '/wge-export-0ld0site0job0abcdefghijklmnopqrs';
mkdir( $old, 0700 );
touch( $old, time() - 2 * HOUR_IN_SECONDS );
WGE_Exporter_Job::cleanup( true );
foreach ( $other as $dir ) {
	check( is_dir( $dir ), 'deactivation keeps a fresh job of another site: ' . basename( $dir ) );
}
check( ! is_dir( $third->dir ), 'deactivation removes this site\'s job' );
check( ! is_dir( $old ), 'a job folder no list names is removed when it is old' );

// ------------------------------------------------------------ what is kept is sealed (second round)

// The files of a job as a request writes and reads them (the plugin's own way, whatever it gives).
$put   = static function ( $h, $bytes ) {
	return is_resource( $h ) ? fwrite( $h, $bytes ) : $h->write( $bytes );
};
$shut  = static function ( $h ) {
	return is_resource( $h ) ? fclose( $h ) : $h->close();
};
$lines = static function ( $h ) {
	$out = array();
	while ( false !== $h && false !== ( $line = ( is_resource( $h ) ? fgets( $h ) : $h->line() ) ) ) {
		$out[] = $line;
	}
	if ( false !== $h ) {
		is_resource( $h ) ? fclose( $h ) : $h->close();
	}
	return $out;
};
$flip  = static function ( $path ) {
	$bytes = (string) file_get_contents( $path );
	$at    = strlen( $bytes ) - 5;
	$bytes[ $at ] = chr( ord( $bytes[ $at ] ) ^ 1 );
	file_put_contents( $path, $bytes );
};

$job    = WGE_Exporter_Job::create( array( 'pages' => array() ) );
$secret = '<rss>visitor@example.com 192.0.2.10 ' . str_repeat( 'abcdefgh', 20000 ) . '</rss>';
$job->write( 'content/wxr-001.xml', $secret );
$raw = (string) file_get_contents( $job->path( 'content/wxr-001.xml' ) );
check( 0 === strpos( $raw, WGE_Exporter_Job::GUARD ) && false === strpos( $raw, 'visitor@example.com' ) && false === strpos( $raw, 'abcdefgh' ), 'a kept file holds nothing of what was written in the clear' );
check( $secret === $job->read( 'content/wxr-001.xml' ), 'a kept file of more than one record is read back as it was written' );
foreach ( array( "a\n", "b\nc", "\n" ) as $part ) {
	$h = $job->open( 'content/links.part', 'ab' );
	$put( $h, $part );
	$shut( $h );
}
check( array( "a\n", "b\n", "c\n" ) === $lines( $job->reader( 'content/links.part' ) ), 'a file added to by three requests is read back line by line' );
$job->write( 'site/site.json', '' );
check( '' === $job->read( 'site/site.json' ), 'an empty file is read back empty' );
$flip( $job->path( 'content/wxr-001.xml' ) );
check( false === $job->read( 'content/wxr-001.xml' ), 'a kept file changed on disk is refused' );
$job->write( 'pages/front-1280.json', '{"version":1}' );
copy( $job->path( 'pages/front-1280.json' ), $job->path( 'pages/front-375.json' ) );
check( false === $job->read( 'pages/front-375.json' ), 'a kept file moved to another name is refused' );
$jobs = get_option( WGE_Exporter_Job::OPTION );
unset( $jobs[ $job->id ]['key'] );
update_option( WGE_Exporter_Job::OPTION, $jobs );
check( null === WGE_Exporter_Job::load( $job->id ), 'a job without its key (an older version\'s) is not taken' );
WGE_Exporter_Job::remove( $job->id );

// ------------------------------------------------------------ the zip (second round)

require __DIR__ . '/../includes/class-wge-exporter-package.php';

/** A zip's files read back by its central directory (false when it has no end, or a file is not right). */
function unzip( $zip ) {
	$end = strrpos( $zip, "PK\x05\x06" );
	if ( false === $end || strlen( $zip ) - $end < 22 ) {
		return false;
	}
	$e   = unpack( 'Vsig/vdisk/vstart/vhere/vcount/Vsize/Voffset/vcomment', substr( $zip, $end, 22 ) );
	$out = array();
	$at  = $e['offset'];
	for ( $i = 0; $i < $e['count']; $i++ ) {
		$c = unpack( 'Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/vint/Vext/Voffset', substr( $zip, $at, 46 ) );
		if ( 0x02014b50 !== $c['sig'] ) {
			return false;
		}
		$name = substr( $zip, $at + 46, $c['name'] );
		$at  += 46 + $c['name'] + $c['extra'] + $c['comment'];
		$l    = unpack( 'Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vname/vextra', substr( $zip, $c['offset'], 30 ) );
		if ( 0x04034b50 !== $l['sig'] ) {
			return false;
		}
		$data = substr( $zip, $c['offset'] + 30 + $l['name'] + $l['extra'], $c['packed'] );
		$data = 8 === $c['method'] ? @gzinflate( $data ) : $data;
		if ( false === $data || strlen( $data ) !== $c['size'] || ( crc32( $data ) & 0xffffffff ) !== $c['crc'] ) {
			return false;
		}
		$out[ $name ] = $data;
	}
	ksort( $out );
	return $out;
}

$job  = WGE_Exporter_Job::create( array( 'pages' => array() ) );
$want = array(
	'content/wxr-001.xml'   => str_repeat( "<item>x</item>\n", 30000 ),
	'content/links.json'    => '',
	'site/site.json'        => "bin\x00\xff" . WGE_Exporter_Job::GUARD . 'tail',
	'pages/front-1280.json' => 'x',
);
$listed = array();
foreach ( $want as $name => $bytes ) {
	$job->write( $name, $bytes );
	$listed[] = array(
		'path'   => $name,
		'size'   => strlen( $bytes ),
		'sha256' => hash( 'sha256', $bytes ),
	);
}
$manifest = json_encode( array( 'format' => 1, 'files' => $listed ) );
$job->write( 'manifest.json', $manifest );
$want['manifest.json'] = $manifest;
ksort( $want );
$checks = method_exists( 'WGE_Exporter_Package', 'check' );
check( $checks && true === WGE_Exporter_Package::check( $job ), 'a whole job may be zipped' );
ob_start();
WGE_Exporter_Package::stream( $job );
$zip = (string) ob_get_clean();
check( $want === unzip( $zip ), 'the zip holds every file as it was written (' . ( function_exists( 'deflate_init' ) ? 'deflated' : 'stored' ) . ')' );
check( $checks && is_wp_error( WGE_Exporter_Package::check( $job, 1024 ) ), 'a job larger than the zip may be is refused before anything is sent' );
file_put_contents( $job->dir . '/content/wxr-002.xml.php', '<rss>planted</rss>' );
check( $checks && is_wp_error( WGE_Exporter_Package::check( $job ) ), 'a job with a file it did not write is refused before anything is sent' );
unlink( $job->dir . '/content/wxr-002.xml.php' );
$flip( $job->path( 'content/wxr-001.xml' ) );
ob_start();
WGE_Exporter_Package::stream( $job );
$zip = (string) ob_get_clean();
check( false === unzip( $zip ), 'a zip with a file changed on disk is left without its end' );
WGE_Exporter_Job::remove( $job->id );

// ------------------------------------------------------------ a sealed file's records (third round)

$job   = WGE_Exporter_Job::create( array( 'pages' => array() ) );
$plain = str_repeat( "<wp:comment_author_email>visitor@example.com</wp:comment_author_email>\n", 4000 );
$job->write( 'content/wxr-001.xml', $plain );
$bytes = (string) file_get_contents( $job->path( 'content/wxr-001.xml' ) );
$recs  = array();
for ( $at = strlen( WGE_Exporter_Job::GUARD ); $at + 4 <= strlen( $bytes ); ) {
	$len    = unpack( 'N', substr( $bytes, $at, 4 ) )[1];
	$recs[] = substr( $bytes, $at, 4 + 24 + $len );
	$at    += 4 + 24 + $len;
}
$put_back = static function ( $name, $records ) use ( $job ) {
	file_put_contents( $job->path( $name ), WGE_Exporter_Job::GUARD . $records );
	return $job->read( $name );
};
$all = implode( '', $recs );
check( count( $recs ) > 2 && $plain === $put_back( 'content/wxr-001.xml', $all ), 'a file\'s records put back as they were are read' );
check( false === $put_back( 'content/wxr-001.xml', $recs[1] . $recs[0] . implode( '', array_slice( $recs, 2 ) ) ), 'a file with two records swapped is refused' );
check( false === $put_back( 'content/wxr-001.xml', implode( '', array_slice( $recs, 0, -1 ) ) ), 'a file cut at a record\'s end is refused' );
check( false === $put_back( 'content/wxr-001.xml', $recs[0] ), 'a file cut to its first record is refused' );
check( false === $put_back( 'content/wxr-001.xml', $recs[0] . $all ), 'a file with a record twice is refused' );
file_put_contents( $job->path( 'content/wxr-001.xml' ), WGE_Exporter_Job::GUARD . $recs[0] );
check( false === $job->digest( 'content/wxr-001.xml' ), 'a file cut at a record\'s end is not put in the manifest' );
$job->write( 'site/site.json', '' );
file_put_contents( $job->path( 'site/site.json' ), WGE_Exporter_Job::GUARD );
check( false === $job->read( 'site/site.json' ), 'an empty file cut of its records is refused (not read as empty)' );

// ------------------------------------------------------------ a plan that cannot be read (third round)

require __DIR__ . '/../includes/class-wge-exporter-content.php';
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'http://shop.example.test' . $path;
	}
}
$job->write( 'plan.json', json_encode( array( 'files' => array( array( 1, 2 ) ), 'home' => array( '1' => 1, '2' => 1 ) ) ) );
$flip( $job->path( 'plan.json' ) );
$links = WGE_Exporter_Content::write_links( $job, 0 );
check( is_wp_error( $links ), 'a plan that cannot be read is an error, never an empty plan' );
WGE_Exporter_Job::remove( $job->id );

// ------------------------------------------------------------ the end

$sealed = function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ? ( ( new ReflectionFunction( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) )->isInternal() ? 'sodium' : 'sodium_compat' ) : ( class_exists( 'ParagonIE_Sodium_Compat' ) ? 'sodium_compat' : 'no sodium' );
echo 'php ' . PHP_VERSION . ' (export\'s temporary folder; ' . $sealed . ', ' . ( function_exists( 'deflate_init' ) ? 'deflate' : 'no deflate' ) . '): ' . $passed . ' passed, ' . count( $failures ) . " failed\n";
foreach ( $failures as $f ) {
	echo "FAIL {$f}\n";
}
exit( array() === $failures ? 0 : 1 );
