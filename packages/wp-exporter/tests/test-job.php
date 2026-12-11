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
 *
 * Run with PHP 7.4 and 8.3 (run-wp.sh does): php test-job.php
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

// ------------------------------------------------------------ the end

echo 'php ' . PHP_VERSION . ' (export\'s temporary folder): ' . $passed . ' passed, ' . count( $failures ) . " failed\n";
foreach ( $failures as $f ) {
	echo "FAIL {$f}\n";
}
exit( array() === $failures ? 0 : 1 );
