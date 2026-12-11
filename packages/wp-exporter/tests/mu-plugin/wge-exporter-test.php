<?php
/**
 * Settings of the WordPress the migration plugin is tested in (run-wp.sh), never shipped: small WXR
 * files so that a small site is split, pages measured without the section marks when asked
 * (?wge_nomarks=1, to see that the marks change nothing), the signed-in user's own nonces, links a
 * theme writes for a signed-in user, and a WXR file that fails when asked. On a measured page: what the
 * server still holds of the measuring's arguments, who the user was before init, the cache constants
 * not set, and a site's script that copies the addresses into words, labels and links. And, when asked:
 * the frame's cookie dropped, a file planted in a job.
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
		// The measuring's first request is sent on (302) with its other arguments: left as it is there,
		// and read on the request it is sent on to.
		if ( ! isset( $_GET['wge_nomarks'] ) || isset( $_GET['wge_measure'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$GLOBALS['wge_test_nomarks'] = true;
		unset( $_GET['wge_nomarks'], $_REQUEST['wge_nomarks'] );
		foreach ( array( 'REQUEST_URI', 'QUERY_STRING', 'REDIRECT_QUERY_STRING' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) ) {
				$value           = (string) preg_replace( '/(^|[?&])wge_nomarks=1(&|$)/', '$1', (string) $_SERVER[ $key ] );
				$_SERVER[ $key ] = (string) preg_replace( '/[?&]$/', '', $value );
			}
		}
	},
	0
);

// Whether the request is one of the measuring's (its first address, or the one the plugin sends the
// frame on to): read before anything takes the arguments out. What follows writes on those pages only.
// Not when the tests ask for a quiet site (option wge_test_quiet: the export WGE's import is tried with,
// e2e.py --phase wge): its measured pages are the theme's alone.
$GLOBALS['wge_test_measuring'] = ( isset( $_GET['wge_measure'] ) || isset( $_GET['wge_frame'] ) ) && ! get_option( 'wge_test_quiet' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

// The export's requests, each with its time, the most memory it took and the limits it ran under, when the
// tests ask for it (option wge_test_record; e2e.py --phase wge reads them: the large site's 30 seconds and
// 128M, classic-theme-import.md §5.1).
if ( get_option( 'wge_test_record' ) && ( wp_doing_ajax() || is_admin() ) ) {
	add_action(
		'shutdown',
		static function () {
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( 'wge_exporter' !== $action && 'wge_exporter_download' !== $action ) {
				return;
			}
			$log   = (array) get_option( 'wge_test_requests', array() );
			$log[] = array(
				'do'     => 'wge_exporter_download' === $action ? 'download' : ( isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '' ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
				'ms'     => (int) round( ( microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000 ),
				'peak'   => memory_get_peak_usage( true ),
				'memory' => (string) ini_get( 'memory_limit' ),
				'time'   => (string) ini_get( 'max_execution_time' ),
			);
			update_option( 'wge_test_requests', array_slice( $log, -400 ), false );
		},
		PHP_INT_MAX
	);
}

// The review's second round: the frame's cookie not sent back (a browser or a proxy that drops it), when
// the tests ask for it (the option wge_test_drop_frame_cookie): the page must not be measured.
if ( $GLOBALS['wge_test_measuring'] && get_option( 'wge_test_drop_frame_cookie' ) ) {
	foreach ( array_keys( $_COOKIE ) as $name ) {
		if ( 0 === strpos( (string) $name, 'wge_frame' ) ) {
			unset( $_COOKIE[ $name ] );
		}
	}
}

// The review's third round: other plugins that decide the user again on a measured page, when the tests
// ask for it (the option wge_test_user_back): "restore" takes the user back from the log-in cookie in a
// determine_current_user filter after the migration plugin's (priority 2000); "late" sets the user on
// template_redirect; "midway" sets the user while the posts are written and sets none again after. A
// page written so is not to be measured (or, for "restore", measured as a visitor all the same).
if ( $GLOBALS['wge_test_measuring'] ) {
	$wge_test_back = (string) get_option( 'wge_test_user_back', '' );
	if ( 'restore' === $wge_test_back ) {
		add_filter(
			'determine_current_user',
			static function ( $user ) {
				if ( ! $user ) {
					$again = wp_validate_auth_cookie( '', 'logged_in' );
					return $again ? $again : $user;
				}
				return $user;
			},
			2000
		);
	} elseif ( 'late' === $wge_test_back ) {
		add_action(
			'template_redirect',
			static function () {
				wp_set_current_user( 1 );
			},
			0
		);
	} elseif ( 'midway' === $wge_test_back ) {
		add_action(
			'loop_start',
			static function () {
				wp_set_current_user( 1 );
			}
		);
		add_action(
			'loop_end',
			static function () {
				wp_set_current_user( 0 );
			}
		);
	}
	// Who the page is written for, at the start of its footer.
	add_action(
		'wp_footer',
		static function () {
			if ( get_current_user_id() > 0 ) {
				echo '<p class="wge-test-user-at-footer">' . (int) get_current_user_id() . '</p>';
			}
		},
		1
	);
}

// The review's fourth round: a post that carries the two metas of a measured page (an editor may write
// them: unfiltered_html on a single site), in every post's content on a measured page, when the tests ask
// for it (option wge_test_post_metas): they must not make the screen take a page.
if ( $GLOBALS['wge_test_measuring'] && get_option( 'wge_test_post_metas' ) ) {
	add_filter(
		'the_content',
		static function ( $content ) {
			return '<meta name="wge-measure" content="1"><meta name="wge-measure-end" content="1">' . $content;
		},
		1
	);
}

// The review's fourth round: the server's own metas, with the frame's values, moved out of their places
// when the tests ask for it (option wge_test_move_metas): "start", the first one from the head into the
// body; "end", the last one from the body into the head. The screen must not take such a page.
if ( $GLOBALS['wge_test_measuring'] && in_array( get_option( 'wge_test_move_metas' ), array( 'start', 'end' ), true ) ) {
	add_action(
		'template_redirect',
		static function () {
			ob_start(
				static function ( $html ) {
					$how = get_option( 'wge_test_move_metas' );
					$re  = 'start' === $how ? '/<meta name="wge-measure" content="[0-9a-f]+">/' : '/<meta name="wge-measure-end" content="[0-9a-f]+">/';
					if ( ! preg_match( $re, $html, $meta ) ) {
						return $html;
					}
					$html = str_replace( $meta[0], '', $html );
					return 'start' === $how
						? preg_replace( '/<body[^>]*>/', '$0' . $meta[0], $html, 1 )
						: str_replace( '</head>', $meta[0] . '</head>', $html );
				}
			);
		},
		PHP_INT_MAX
	);
}

// The review's fifth round: a plugin that prints an element of the body early in wp_head (priority -100),
// so that the HTML parser closes the head there, when the tests ask for it (option wge_test_head_div). The
// measuring's start meta comes before it, in the head, and the page is measured.
if ( $GLOBALS['wge_test_measuring'] && get_option( 'wge_test_head_div' ) ) {
	add_action(
		'wp_head',
		static function () {
			echo '<div class="wge-test-headdiv">x</div>' . "\n";
		},
		-100
	);
}

// Who the user is before init (setup_theme, after every plugin is loaded): a measured page is a visitor's
// from the start, so that nothing decided before init is the administrator's.
$GLOBALS['wge_test_user_before_init'] = 0;
add_action(
	'setup_theme',
	static function () {
		if ( $GLOBALS['wge_test_measuring'] ) {
			$GLOBALS['wge_test_user_before_init'] = get_current_user_id();
		}
	}
);

// On a measured page, what the server still holds of the measuring's arguments (any value of the request
// that names them, the cookie's header included), who the user was before init, and which of the page
// caches' "do not cache" constants are not set: written so that the tests see them in the page.
add_action(
	'wp_footer',
	static function () {
		if ( ! $GLOBALS['wge_test_measuring'] ) {
			return;
		}
		$found = array();
		$look  = static function ( $where, $values ) use ( &$found, &$look ) {
			foreach ( (array) $values as $key => $value ) {
				if ( is_array( $value ) ) {
					$look( $where . '.' . $key, $value );
					continue;
				}
				if ( preg_match( '/wge_measure|_wpnonce|wge_frame/', (string) $key . '=' . (string) $value ) ) {
					$found[] = $where . '.' . $key;
				}
			}
		};
		$look( 'GET', $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$look( 'REQUEST', $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$look( 'COOKIE', $_COOKIE );
		$look( 'SERVER', $_SERVER );
		if ( array() !== $found ) {
			echo '<p class="wge-test-server-args">' . esc_html( implode( ' ', $found ) ) . '</p>';
		}
		if ( $GLOBALS['wge_test_user_before_init'] > 0 ) {
			echo '<p class="wge-test-early-user">' . (int) $GLOBALS['wge_test_user_before_init'] . '</p>';
		}
		$missing = array();
		foreach ( array( 'DONOTCACHEPAGE', 'DONOTCACHEOBJECT', 'DONOTCACHEDB', 'DONOTMINIFY', 'DONOTCDN' ) as $name ) {
			if ( ! defined( $name ) ) {
				$missing[] = $name;
			}
		}
		if ( array() !== $missing ) {
			echo '<p class="wge-test-cache-missing">' . esc_html( implode( ' ', $missing ) ) . '</p>';
		}
		// The review's fourth round: who a plugin finds when it reads the log-in cookie itself (without
		// setting the user), and which cookies of a signed-in user the request still carries.
		$cookie_user = (int) wp_validate_auth_cookie( '', 'logged_in' );
		if ( $cookie_user > 0 ) {
			echo '<p class="wge-test-cookie-user">' . (int) $cookie_user . '</p>';
		}
		$signed = array();
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( preg_match( '/^(wordpress_|wp-settings-|wp-postpass_|comment_author_)/', (string) $name ) ) {
				$signed[] = 'COOKIE.' . preg_replace( '/_[0-9a-f]{32}$/', '_…', (string) $name );
			}
		}
		if ( isset( $_SERVER['HTTP_COOKIE'] ) && preg_match( '/(^|;\s*)(wordpress_|wp-settings-|wp-postpass_|comment_author_)/', (string) $_SERVER['HTTP_COOKIE'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$signed[] = 'SERVER.HTTP_COOKIE';
		}
		if ( array() !== $signed ) {
			echo '<p class="wge-test-login-cookie">' . esc_html( implode( ' ', $signed ) ) . '</p>';
		}
	},
	90
);

// A site's script on a measured page (share buttons are often made so): links and words made from the
// page's own address, and from the frame's address as the export screen gave it (window.frameElement,
// and the screen's own iframe, which a script of the same origin can read), and from the screen's nonce
// (a script that reads the screen): encoded once and four times, in base64 (in a query, in a path, cut
// by line breaks, three times over), in hex, as words and as an aria-label. None of the nonces may reach
// the export. The frame's address as read is kept for the tests (localStorage, wge_test_frame_src). (Out
// of the page's flow, so that the words, longer or shorter with the address, move nothing else.)
add_action(
	'wp_footer',
	static function () {
		if ( ! $GLOBALS['wge_test_measuring'] ) {
			return;
		}
		?>
<div class="wge-test-js" id="wge-test-js" style="position:absolute;top:0;left:0;width:200px;height:20px;overflow:hidden;font-size:4px"><script>
(function () {
  var box = document.getElementById('wge-test-js');
  var add = function (href, words, label) {
    var a = document.createElement('a');
    a.href = href;
    a.textContent = words;
    if (label) a.setAttribute('aria-label', label);
    box.appendChild(a);
  };
  var hex = function (s) {
    var out = '';
    for (var i = 0; i < s.length; i++) out += ('0' + s.charCodeAt(i).toString(16)).slice(-2);
    return out;
  };
  var copies = function (name, address) {
    var e4 = address;
    for (var i = 0; i < 4; i++) e4 = encodeURIComponent(e4);
    add('https://share.example.com/?u=' + encodeURIComponent(address), name + '-share-1');
    add('https://share.example.com/?u=' + e4, name + '-share-4');
    add('https://share.example.com/?b=' + btoa(address), name + '-share-b64', 'Share ' + address);
    add('https://share.example.com/s/' + btoa(address), name + '-share-b64-path');
    add('https://share.example.com/t/' + btoa(btoa(btoa(address))), name + '-share-b64-thrice');
    var p = document.createElement('p');
    p.textContent = name + '-words ' + address + ' ' + btoa(address) + ' ' + hex(address) + ' ' + btoa(address).replace(/(.{8})/g, '$1\n');
    box.appendChild(p);
  };
  copies('here', location.href);
  var frame = null;
  try { frame = window.frameElement; } catch (e) { frame = null; }
  if (frame) copies('frame', frame.getAttribute('src') || '');
  try {
    var screen = window.parent !== window ? window.parent.document : null;
    var own = screen ? screen.querySelector('#wge-frames iframe') : null;
    if (own) {
      copies('screen-frame', own.getAttribute('src') || '');
      window.parent.localStorage.setItem('wge_test_frame_src', own.getAttribute('src') || '');
    }
    var config = screen ? screen.getElementById('wge-exporter-config') : null;
    if (config) copies('screen-nonce', 'nonce=' + JSON.parse(config.textContent).nonce);
  } catch (e) { /* not in the screen */ }
})();
</script></div>
		<?php
	},
	95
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

// A plugin or theme that keeps the address it was asked for on init before the migration plugin (as a
// cache or share plugin may), and writes links with it whoever is signed in, on a measured page: the
// address itself, a share link with it encoded once and twice, a link of this site with arguments named
// like nonces, the log-in page and an admin page. The screen's second line (admin.js, clean()) takes out
// what is left of them.
$GLOBALS['wge_test_early_here'] = '';
add_action(
	'init',
	static function () {
		if ( $GLOBALS['wge_test_measuring'] ) {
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
		if ( 'dropcookie' === $do ) {
			update_option( 'wge_test_drop_frame_cookie', ! empty( $_POST['on'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_send_json( array( 'ok' => true ) );
		}
		// e2e.py --phase wge: a quiet site, the export's requests recorded, and what a page holds as saved.
		if ( 'quiet' === $do || 'record' === $do ) {
			update_option( 'quiet' === $do ? 'wge_test_quiet' : 'wge_test_record', ! empty( $_POST['on'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			delete_option( 'wge_test_requests' );
			wp_send_json( array( 'ok' => true ) );
		}
		if ( 'requests' === $do ) {
			wp_send_json( array( 'requests' => (array) get_option( 'wge_test_requests', array() ) ) );
		}
		if ( 'content' === $do || 'meta' === $do ) {
			$post = get_post( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$meta = array();
			foreach ( $post ? get_post_meta( $post->ID ) : array() as $key => $values ) {
				if ( '_' !== substr( (string) $key, 0, 1 ) ) {
					$meta[ $key ] = $values[0];
				}
			}
			wp_send_json( 'content' === $do ? array( 'content' => $post ? $post->post_content : null ) : array( 'meta' => $meta ) );
		}
		if ( 'userback' === $do ) {
			update_option( 'wge_test_user_back', isset( $_POST['how'] ) ? sanitize_key( wp_unslash( $_POST['how'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_send_json( array( 'ok' => true ) );
		}
		if ( 'postmetas' === $do ) {
			update_option( 'wge_test_post_metas', ! empty( $_POST['on'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_send_json( array( 'ok' => true ) );
		}
		if ( 'movemetas' === $do ) {
			update_option( 'wge_test_move_metas', isset( $_POST['how'] ) ? sanitize_key( wp_unslash( $_POST['how'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_send_json( array( 'ok' => true ) );
		}
		if ( 'headdiv' === $do ) {
			update_option( 'wge_test_head_div', ! empty( $_POST['on'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_send_json( array( 'ok' => true ) );
		}
		// A file put in the current user's job as the job never writes one (no first line, in the clear):
		// the download must refuse the job rather than leave it out of the zip.
		if ( 'plant' === $do ) {
			$planted = array();
			foreach ( WGE_Exporter_Job::all() as $job ) {
				if ( (int) $job['user'] === get_current_user_id() && isset( $job['dir'] ) && is_dir( $job['dir'] . '/content' ) ) {
					file_put_contents( $job['dir'] . '/content/wxr-099.xml.php', '<rss>planted</rss>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					$planted[] = basename( $job['dir'] );
				}
			}
			wp_send_json( array( 'planted' => $planted ) );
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
