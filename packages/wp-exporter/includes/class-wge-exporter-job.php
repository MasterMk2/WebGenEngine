<?php
/**
 * One export in progress: its folder of temporary files, its state, and the cleaning up
 * (docs/design/classic-theme-import.md §1.4.5, §1.4.7).
 *
 * The folder is under WordPress's temporary folder (get_temp_dir()), named with this site's mark and an
 * id that cannot be guessed, made 700 by this request and no one else's. WordPress falls back to
 * wp-content/ when PHP has no usable temporary folder, and a server may serve that without reading
 * .htaccess (nginx, IIS, Apache with AllowOverride None). So nothing is kept there as it is: every file
 * is a .php whose first line stops PHP at once (GUARD), and is read back without that line; a server
 * that runs PHP gives nothing for it. The zip is never kept: the download writes it as it goes. The
 * folder also gets an index.php and an .htaccess that refuses every request, for the servers that read it.
 *
 * A job belongs to the user who started it; each user has one at most. What is left is removed an hour
 * later (by the scheduled clean-up, and whenever the export screen is opened), and when the plugin is
 * deactivated or deleted. Another site's jobs in a shared temporary folder are left alone, but for their
 * age.
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An export's folder and state.
 */
class WGE_Exporter_Job {

	/** The option that lists the jobs: id => array( 'user', 'created', 'dir' ). */
	const OPTION = 'wge_exporter_jobs';
	/** The scheduled clean-up's hook. */
	const CLEANUP = 'wge_exporter_cleanup';
	/** How long a job is kept, in seconds. */
	const MAX_AGE = 3600;
	/** The prefix of a job's folder. */
	const PREFIX = 'wge-export-';
	/**
	 * The first line of every file kept: a server that runs PHP stops there, and does not even read on
	 * (__halt_compiler: what follows, a WXR's "<?xml" or a post's own "<?php", is never parsed).
	 */
	const GUARD = "<?php exit; __halt_compiler();\n";

	/** @var string */
	public $id;
	/** @var string The folder, with no trailing slash. */
	public $dir;
	/** @var array The state (state.json). */
	public $state;

	/**
	 * @param string $id    The job's id.
	 * @param string $dir   Its folder.
	 * @param array  $state Its state.
	 */
	private function __construct( $id, $dir, array $state ) {
		$this->id    = $id;
		$this->dir   = $dir;
		$this->state = $state;
	}

	/**
	 * The folder the jobs' folders are made in, with no trailing slash.
	 *
	 * @return string
	 */
	public static function base() {
		return untrailingslashit( get_temp_dir() );
	}

	/**
	 * This site's mark in its jobs' folders' names (12 letters of its salted hash), so that sites
	 * sharing a temporary folder tell their jobs apart.
	 *
	 * @return string
	 */
	public static function site_mark() {
		return substr( wp_hash( 'wge-exporter-site' ), 0, 12 );
	}

	/**
	 * A job's folder.
	 *
	 * @param string $id The job's id.
	 * @return string
	 */
	private static function folder( $id ) {
		return self::base() . '/' . self::PREFIX . self::site_mark() . '-' . $id;
	}

	/**
	 * Whether the temporary folder is one the web server serves (under WordPress or wp-content).
	 *
	 * @return bool
	 */
	public static function in_public() {
		$real = wp_normalize_path( (string) realpath( self::base() ) );
		foreach ( array( ABSPATH, WP_CONTENT_DIR ) as $root ) {
			$root = wp_normalize_path( untrailingslashit( (string) realpath( $root ) ) );
			if ( '' !== $root && '' !== $real && 0 === strpos( $real . '/', $root . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A new job for the current user (the user's earlier one, and every job too old, removed first).
	 *
	 * @param array $state The state to start with.
	 * @return WGE_Exporter_Job|WP_Error
	 */
	public static function create( array $state ) {
		self::cleanup();
		$user = get_current_user_id();
		foreach ( self::all() as $id => $job ) {
			if ( (int) $job['user'] === $user ) {
				self::remove( $id );
			}
		}
		$base = self::base();
		if ( ! wp_is_writable( $base ) ) {
			return new WP_Error( 'wge-temp', 'WordPress の一時フォルダに書き込めません。サーバー管理者に確認してください。' );
		}
		$id  = strtolower( wp_generate_password( 32, false, false ) );
		$dir = self::folder( $id );
		if ( ! self::make_folder( $dir ) ) {
			return new WP_Error( 'wge-temp', 'WordPress の一時フォルダにフォルダを作成できません。サーバー管理者に確認してください。' );
		}
		self::shield( $dir );
		$jobs        = self::all();
		$jobs[ $id ] = array(
			'user'    => $user,
			'created' => time(),
			'dir'     => $dir,
		);
		update_option( self::OPTION, $jobs, false );
		$state = array_merge(
			$state,
			array(
				'id'      => $id,
				'user'    => $user,
				'created' => time(),
			)
		);
		$job = new self( $id, $dir, $state );
		$job->save();
		return $job;
	}

	/**
	 * Makes a folder of a job: 700 from the start, made here (not one already there, nor a link), owned
	 * by this process. A folder that is not all of that is left as it is and refused.
	 *
	 * @param string $dir The folder.
	 * @return bool
	 */
	private static function make_folder( $dir ) {
		if ( file_exists( $dir ) || is_link( $dir ) ) {
			return false;
		}
		if ( ! @mkdir( $dir, 0700 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.dir_mkdir_dirname
			return false;
		}
		clearstatcache( true, $dir );
		if ( is_link( $dir ) || ! is_dir( $dir ) ) {
			return false;
		}
		if ( function_exists( 'posix_geteuid' ) && fileowner( $dir ) !== posix_geteuid() ) {
			return false;
		}
		if ( ! @chmod( $dir, 0700 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			return false;
		}
		return true;
	}

	/**
	 * The current user's job of this id, or null.
	 *
	 * @param mixed $id The id the request gave.
	 * @return WGE_Exporter_Job|null
	 */
	public static function load( $id ) {
		if ( ! is_string( $id ) || ! preg_match( '/^[a-z0-9]{32}$/', $id ) ) {
			return null;
		}
		$jobs = self::all();
		if ( ! isset( $jobs[ $id ] ) || (int) $jobs[ $id ]['user'] !== get_current_user_id() ) {
			return null;
		}
		$dir = self::folder( $id );
		if ( is_link( $dir ) || ! is_dir( $dir ) || time() - (int) $jobs[ $id ]['created'] > self::MAX_AGE ) {
			return null;
		}
		$job   = new self( $id, $dir, array() );
		$text  = $job->read( 'state.json' );
		$state = is_string( $text ) ? json_decode( $text, true ) : null;
		if ( ! is_array( $state ) ) {
			return null;
		}
		$job->state = $state;
		return $job;
	}

	/**
	 * Writes the state.
	 */
	public function save() {
		$this->write( 'state.json', wp_json_encode( $this->state ) );
	}

	/**
	 * Writes a file of the job (its name relative to the job's folder; folders are made).
	 *
	 * @param string $name  The name, such as "site/site.json".
	 * @param string $bytes What to write.
	 * @return bool
	 */
	public function write( $name, $bytes ) {
		$out = $this->open( $name, 'wb' );
		if ( false === $out ) {
			return false;
		}
		$done = false !== fwrite( $out, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $done;
	}

	/**
	 * Opens a file of the job to write ("wb") or to add to ("ab"), its first line written when it is
	 * new; false when it cannot be.
	 *
	 * @param string $name The name.
	 * @param string $mode "wb" or "ab".
	 * @return resource|false
	 */
	public function open( $name, $mode ) {
		$path = $this->path( $name );
		if ( ! $this->make_parents( dirname( $path ) ) || is_link( $path ) ) {
			return false;
		}
		$new = 'wb' === $mode || ! file_exists( $path );
		$out = fopen( $path, $mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $out ) {
			return false;
		}
		if ( $new ) {
			fwrite( $out, self::GUARD ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		return $out;
	}

	/**
	 * A file of the job as it was written, or false.
	 *
	 * @param string $name The name.
	 * @return string|false
	 */
	public function read( $name ) {
		$in = $this->reader( $name );
		if ( false === $in ) {
			return false;
		}
		$bytes = stream_get_contents( $in );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $bytes;
	}

	/**
	 * A file of the job opened to read, past its first line; false when it is not there or not one the
	 * job wrote.
	 *
	 * @param string $name The name.
	 * @return resource|false
	 */
	public function reader( $name ) {
		$path = $this->path( $name );
		if ( is_link( $path ) || ! is_file( $path ) ) {
			return false;
		}
		$in = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $in ) {
			return false;
		}
		if ( fread( $in, strlen( self::GUARD ) ) !== self::GUARD ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		return $in;
	}

	/**
	 * Whether the job has written a file of this name.
	 *
	 * @param string $name The name.
	 * @return bool
	 */
	public function has( $name ) {
		return is_file( $this->path( $name ) ) && ! is_link( $this->path( $name ) );
	}

	/**
	 * A file's size as it was written (without its first line).
	 *
	 * @param string $name The name.
	 * @return int
	 */
	public function size( $name ) {
		return max( 0, (int) filesize( $this->path( $name ) ) - strlen( self::GUARD ) );
	}

	/**
	 * A file's SHA-256 as it was written (without its first line).
	 *
	 * @param string $name The name.
	 * @return string
	 */
	public function sha256( $name ) {
		$in  = $this->reader( $name );
		$ctx = hash_init( 'sha256' );
		if ( false !== $in ) {
			hash_update_stream( $ctx, $in );
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return hash_final( $ctx );
	}

	/**
	 * Removes a file of the job.
	 *
	 * @param string $name The name.
	 */
	public function delete( $name ) {
		if ( $this->has( $name ) ) {
			unlink( $this->path( $name ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * Where a file of the job is kept: its name, ".php".
	 *
	 * @param string $name The name, such as "site/site.json".
	 * @return string
	 */
	public function path( $name ) {
		return $this->dir . '/' . $name . '.php';
	}

	/**
	 * Makes the folders between the job's folder and a file's, 700 each.
	 *
	 * @param string $dir A folder in the job's folder.
	 * @return bool
	 */
	private function make_parents( $dir ) {
		if ( $dir === $this->dir ) {
			return is_dir( $dir ) && ! is_link( $dir );
		}
		if ( 0 !== strpos( $dir, $this->dir . '/' ) || ! $this->make_parents( dirname( $dir ) ) ) {
			return false;
		}
		if ( is_dir( $dir ) && ! is_link( $dir ) ) {
			return true;
		}
		return self::make_folder( $dir );
	}

	/**
	 * Every job: id => array( 'user', 'created', 'dir' ).
	 *
	 * @return array
	 */
	public static function all() {
		$jobs = get_option( self::OPTION, array() );
		return is_array( $jobs ) ? $jobs : array();
	}

	/**
	 * Removes a job: its folder and its line.
	 *
	 * @param string $id The job's id.
	 */
	public static function remove( $id ) {
		if ( is_string( $id ) && preg_match( '/^[a-z0-9]{32}$/', $id ) ) {
			self::remove_tree( self::folder( $id ) );
		}
		$jobs = self::all();
		unset( $jobs[ $id ] );
		update_option( self::OPTION, $jobs, false );
	}

	/**
	 * Removes this site's jobs older than MAX_AGE (all of them when $all), and the job folders the list
	 * does not name: this site's when they are old (or $all), any other one (another site's, an older
	 * version's) only when it is old.
	 *
	 * @param bool $all Whether to remove every job of this site, whatever its age.
	 */
	public static function cleanup( $all = false ) {
		foreach ( self::all() as $id => $job ) {
			if ( $all || time() - (int) $job['created'] > self::MAX_AGE ) {
				self::remove( $id );
			}
		}
		$listed = self::all();
		$mine   = self::PREFIX . self::site_mark() . '-';
		foreach ( (array) glob( self::base() . '/' . self::PREFIX . '*', GLOB_ONLYDIR ) as $dir ) {
			$name = basename( $dir );
			$old  = time() - (int) @filemtime( $dir ) > self::MAX_AGE; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( 0 === strpos( $name, $mine ) ) {
				$id = substr( $name, strlen( $mine ) );
				if ( ! isset( $listed[ $id ] ) && ( $all || $old ) ) {
					self::remove_tree( $dir );
				}
			} elseif ( $old && preg_match( '/^' . self::PREFIX . '(?:[0-9a-f]{12}-)?[a-z0-9]{32}$/', $name ) ) {
				self::remove_tree( $dir );
			}
		}
		if ( $all ) {
			delete_option( self::OPTION );
		}
	}

	/** When the plugin is activated, and on the admin screens when it is not there: the hourly clean-up. */
	public static function activate() {
		if ( ! wp_next_scheduled( self::CLEANUP ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP );
		}
	}

	/** When the plugin is deactivated: no clean-up scheduled, and none of this site's jobs left. */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CLEANUP );
		self::cleanup( true );
	}

	/**
	 * For the servers that read them: an index.php that gives nothing and an .htaccess that refuses every
	 * request, when the folder is one the web server serves.
	 *
	 * @param string $dir The folder.
	 */
	private static function shield( $dir ) {
		if ( self::in_public() ) {
			file_put_contents( $dir . '/index.php', self::GUARD ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Removes a folder of a job and everything in it (links are removed, never followed).
	 *
	 * @param string $dir The folder: a job's, nothing else.
	 */
	private static function remove_tree( $dir ) {
		$base = self::base();
		if ( 0 !== strpos( $dir, $base . '/' . self::PREFIX ) || is_link( $dir ) || ! is_dir( $dir ) ) {
			return;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				@unlink( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
