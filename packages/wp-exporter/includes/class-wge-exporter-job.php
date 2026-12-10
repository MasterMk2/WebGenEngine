<?php
/**
 * One export in progress: its folder of temporary files, its state, and the cleaning up
 * (docs/design/classic-theme-import.md §1.4.5).
 *
 * The folder is under WordPress's temporary folder (get_temp_dir()), named so that it cannot be
 * guessed. When that is a folder the web server serves (WordPress falls back to wp-content), the
 * folder also gets an index.php and an .htaccess that refuses every request. The files are never
 * given out by address: only the download (WGE_Exporter::download) hands out the zip, to its owner.
 * A job belongs to the user who started it; each user has one at most. What is left is removed an
 * hour later by the scheduled clean-up, and when the plugin is deactivated or deleted.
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
	 * A new job for the current user (the user's earlier one is removed first).
	 *
	 * @param array $state The state to start with.
	 * @return WGE_Exporter_Job|WP_Error
	 */
	public static function create( array $state ) {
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
		$dir = $base . '/' . self::PREFIX . $id;
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'wge-temp', 'WordPress の一時フォルダにフォルダを作成できません。サーバー管理者に確認してください。' );
		}
		@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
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
		$dir = self::base() . '/' . self::PREFIX . $id;
		if ( ! is_dir( $dir ) || time() - (int) $jobs[ $id ]['created'] > self::MAX_AGE ) {
			return null;
		}
		$text  = @file_get_contents( $dir . '/state.json' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$state = is_string( $text ) ? json_decode( $text, true ) : null;
		if ( ! is_array( $state ) ) {
			return null;
		}
		return new self( $id, $dir, $state );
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
		$path = $this->path( $name );
		if ( ! wp_mkdir_p( dirname( $path ) ) ) {
			return false;
		}
		return false !== file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * A file's path in the job's folder.
	 *
	 * @param string $name The name, such as "site/site.json".
	 * @return string
	 */
	public function path( $name ) {
		return $this->dir . '/' . $name;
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
			self::remove_tree( self::base() . '/' . self::PREFIX . $id );
		}
		$jobs = self::all();
		unset( $jobs[ $id ] );
		update_option( self::OPTION, $jobs, false );
	}

	/**
	 * Removes the jobs older than MAX_AGE (all of them when $all), and any job's folder left in the
	 * temporary folder that no job lists and that is as old.
	 *
	 * @param bool $all Whether to remove every job, whatever its age.
	 */
	public static function cleanup( $all = false ) {
		foreach ( self::all() as $id => $job ) {
			if ( $all || time() - (int) $job['created'] > self::MAX_AGE ) {
				self::remove( $id );
			}
		}
		$listed = self::all();
		foreach ( (array) glob( self::base() . '/' . self::PREFIX . '*', GLOB_ONLYDIR ) as $dir ) {
			$id = substr( basename( $dir ), strlen( self::PREFIX ) );
			if ( preg_match( '/^[a-z0-9]{32}$/', $id ) && ! isset( $listed[ $id ] ) && ( $all || time() - (int) @filemtime( $dir ) > self::MAX_AGE ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				self::remove_tree( $dir );
			}
		}
		if ( $all ) {
			delete_option( self::OPTION );
		}
	}

	/** When the plugin is activated: the hourly clean-up. */
	public static function activate() {
		if ( ! wp_next_scheduled( self::CLEANUP ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP );
		}
	}

	/** When the plugin is deactivated: no clean-up scheduled, and nothing left. */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CLEANUP );
		self::cleanup( true );
	}

	/**
	 * A folder the web server might serve refuses every request (index.php, .htaccess).
	 *
	 * @param string $dir The folder.
	 */
	private static function shield( $dir ) {
		$served = array( untrailingslashit( ABSPATH ), untrailingslashit( WP_CONTENT_DIR ) );
		$real   = wp_normalize_path( (string) realpath( $dir ) );
		foreach ( $served as $root ) {
			$root = wp_normalize_path( (string) realpath( $root ) );
			if ( '' !== $root && 0 === strpos( $real . '/', $root . '/' ) ) {
				file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return;
			}
		}
	}

	/**
	 * Removes a folder of a job and everything in it (links are removed, never followed).
	 *
	 * @param string $dir The folder: a job's, nothing else.
	 */
	private static function remove_tree( $dir ) {
		$base = self::base();
		if ( 0 !== strpos( $dir, $base . '/' . self::PREFIX ) || ! is_dir( $dir ) || is_link( $dir ) ) {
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
