<?php
/**
 * Settings of the WordPress the migration plugin is tested in (run-wp.sh), never shipped: small WXR
 * files so that a small site is split, pages measured without the section marks when asked
 * (?wge_nomarks=1, to see that the marks change nothing), the signed-in user's own nonces, links a
 * theme writes for a signed-in user, and a WXR file that fails when asked.
 *
 * @package WGE_Exporter
 */

add_filter(
	'wge_exporter_chunk_items',
	static function ( $items ) {
		$test = (int) get_option( 'wge_test_chunk_items', 0 );
		return $test > 0 ? $test : $items;
	}
);

// The signed-in user's own nonces of the export screen and of a measured page, so that the tests can
// send a user who may not export with a nonce that is right for them (and see the capability refuse).
add_action(
	'wp_ajax_wge_test_nonces',
	static function () {
		wp_send_json(
			array(
				'exporter' => wp_create_nonce( 'wge_exporter' ),
				'measure'  => wp_create_nonce( 'wge_measure' ),
			)
		);
	}
);

// ?wge_nomarks=1, read and taken out of the request before anything else, so that the page without its
// marks is asked for at the same address as the page with them (a menu's current item depends on it).
$GLOBALS['wge_test_nomarks'] = false;
add_action(
	'init',
	static function () {
		if ( ! isset( $_GET['wge_nomarks'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$GLOBALS['wge_test_nomarks'] = true;
		unset( $_GET['wge_nomarks'], $_REQUEST['wge_nomarks'] );
		foreach ( array( 'REQUEST_URI', 'QUERY_STRING' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) ) {
				$_SERVER[ $key ] = (string) preg_replace( '/[?&]?wge_nomarks=1$/', '', (string) $_SERVER[ $key ] );
			}
		}
	},
	0
);
add_filter(
	'wge_exporter_marks',
	static function ( $marks ) {
		return $GLOBALS['wge_test_nomarks'] ? false : $marks;
	}
);

// Links a theme may write for a signed-in user (the review of 2026-12-11): "log out and come back here"
// (the current address in redirect_to), a share link with the current address, a link with a nonce
// under another name, the profile page. None of it may reach the export.
add_action(
	'wp_footer',
	static function () {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$here = home_url( add_query_arg( null, null ) );
		echo '<p class="wge-test-links">';
		echo '<a href="' . esc_url( wp_logout_url( $here ) ) . '">log out</a> ';
		echo '<a href="' . esc_url( 'https://share.example.com/?u=' . rawurlencode( $here ) ) . '">share</a> ';
		echo '<a href="' . esc_url( add_query_arg( array( 'action' => 'wge_test_fav', 'security' => wp_create_nonce( 'wge_test_fav' ) ), admin_url( 'admin-ajax.php' ) ) ) . '">favourite</a> ';
		echo '<a href="' . esc_url( admin_url( 'profile.php' ) ) . '">profile</a>';
		echo '</p>';
	},
	100
);

// A plugin or theme that keeps the address it was asked for before the migration plugin takes the
// measuring's arguments out (read on init before it, as a cache or share plugin may), and writes links
// with it whoever is signed in: only the export screen's second line (admin.js, clean()) can take them
// out. The address itself, a share link with it encoded once and twice, a link of this site with
// arguments named like nonces, the log-in page and an admin page.
$GLOBALS['wge_test_early_here'] = '';
add_action(
	'init',
	static function () {
		if ( isset( $_GET['wge_measure'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$GLOBALS['wge_test_early_here'] = home_url( add_query_arg( null, null ) );
		}
	},
	0
);
add_action(
	'wp_footer',
	static function () {
		$here = $GLOBALS['wge_test_early_here'];
		if ( '' === $here ) {
			return;
		}
		echo '<p class="wge-test-early">';
		echo '<a href="' . esc_url( $here ) . '">here</a> ';
		echo '<a href="' . esc_url( 'https://share.example.com/?u=' . rawurlencode( $here ) ) . '">share</a> ';
		echo '<a href="' . esc_url( 'https://share.example.com/?u=' . rawurlencode( rawurlencode( $here ) ) ) . '">share twice</a> ';
		echo '<a href="' . esc_url( home_url( '/?wge_fav=1&security=abc123def4&my_nonce=def456abc7' ) ) . '">favourite</a> ';
		echo '<a href="' . esc_url( wp_login_url( home_url( '/' ) ) ) . '">log in</a> ';
		echo '<a href="' . esc_url( admin_url( 'profile.php' ) ) . '">profile</a>';
		echo '</p>';
	},
	100
);

// What the export screen asks of the server, before and after, in the debug log ("wge-test:"): to see
// what became of a closed tab's cancel.
add_action(
	'wp_ajax_wge_exporter',
	static function () {
		$count = static function () {
			return count( (array) glob( untrailingslashit( get_temp_dir() ) . '/wge-export-*', GLOB_ONLYDIR ) );
		};
		$what  = ( isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '' ) . ' ' . ( isset( $_POST['job'] ) ? substr( sanitize_key( wp_unslash( $_POST['job'] ) ), 0, 6 ) : '-' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		error_log( 'wge-test: ' . $what . ' user ' . get_current_user_id() . ' folders ' . $count() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		add_action(
			'shutdown',
			static function () use ( $what, $count ) {
				error_log( 'wge-test: ' . $what . ' done, folders ' . $count() . ', response ' . http_response_code() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		);
	},
	0
);

// For an administrator, what the tests look at from the browser's side: the files of the current user's
// job (their addresses), how many job folders there are, and the option that breaks a WXR file.
add_action(
	'wp_ajax_wge_test',
	static function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json( array( 'error' => 'forbidden' ), 403 );
		}
		$base = untrailingslashit( get_temp_dir() );
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( 'break' === $do ) {
			update_option( 'wge_test_break_wxr', ! empty( $_POST['on'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_send_json( array( 'ok' => true ) );
		}
		$dirs = glob( $base . '/wge-export-*', GLOB_ONLYDIR );
		if ( 'jobs' === $do ) {
			wp_send_json( array( 'jobs' => count( (array) $dirs ) ) );
		}
		// The addresses of every file of every job folder, when the temporary folder is under the site.
		$root = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$urls = array();
		foreach ( (array) $dirs as $dir ) {
			$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $items as $item ) {
				$path = wp_normalize_path( $item->getPathname() );
				if ( $item->isFile() && 0 === strpos( $path, $root . '/' ) ) {
					$urls[] = site_url( substr( $path, strlen( $root ) ) );
				}
			}
			$rel = wp_normalize_path( $dir );
			if ( 0 === strpos( $rel, $root . '/' ) ) {
				foreach ( array( 'export.zip', 'state.json', 'content/wxr-001.xml', 'pages/front-1280.json' ) as $name ) {
					$urls[] = site_url( substr( $rel, strlen( $root ) ) . '/' . $name );
				}
			}
		}
		wp_send_json( array( 'base' => $base, 'urls' => $urls ) );
	}
);

// When asked (the option wge_test_break_wxr), another query takes the ids before export_wp()'s own, so
// that writing a WXR file fails: the screen's failure must leave no temporary files.
add_action(
	'export_wp',
	static function () {
		global $wpdb;
		if ( get_option( 'wge_test_break_wxr' ) ) {
			$wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post'" );
		}
	}
);
