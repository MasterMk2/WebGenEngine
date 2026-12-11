<?php
/**
 * A page of the site as it is measured (docs/design/classic-theme-import.md §1.4.3, §1.4.7). The export
 * screen asks the server for the frame's address of a page (admin-ajax, its nonce, a user who may export:
 * frame()): the page's address with a mark of its own (?wge_frame=…, for one request), and, in that
 * answer, an HttpOnly cookie for it (two minutes). The iframe is opened at that address: nothing in the
 * screen, nor in the page's own address (which its scripts read and copy, as share buttons do), could be
 * used again. (Before, the iframe was opened with ?wge_measure=1 and a nonce, and sent on with a 302;
 * that address measures nothing now.)
 *
 * The mark's request, with its cookie, is the measured page, once: the mark and the cookie are used up.
 * It is a visitor's from the moment WordPress asks who the user is (determine_current_user, last of its
 * filters), with nothing left of the measuring's arguments in what WordPress reads of the request,
 * without the admin bar and the edit links, not to be cached, and carries the section marks: HTML
 * comments around WordPress's output, which change nothing of how the page looks and tell WGE where the
 * content, the menus, the widgets and the logo are. It says it was measured with a meta in its head and
 * another at the end of its footer, each only while the user is none and has been none since the mark
 * was used (set_current_user is watched): a page another plugin wrote for a user on the way is not
 * taken. A mark without its cookie (asked again, or never given) is refused to a user who may export,
 * never measured as them; to anyone else it is an ordinary page.
 *
 * Any other request (every visitor's) is left exactly as it was.
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The marks of a measured page.
 */
class WGE_Exporter_Measure {

	/** The frame's mark: the argument of the frame's address, and its cookie's prefix. */
	const FRAME = 'wge_frame';
	/** How long a frame's mark and cookie last, in seconds. */
	const FRAME_LIFE = 120;
	/** The measuring's arguments (and the former ones), never left in what WordPress reads of the request. */
	const ARGS = array( 'wge_measure', '_wpnonce', 'wge_frame' );

	/** Cookies of a signed-in user (or of one who commented, or opened a protected post), by their names' start. */
	const SIGNED_IN = array( 'wordpress_', 'wp-settings-', 'wp-postpass_', 'comment_author_' );

	/** @var string|null The mark of the frame being measured, once its cookie is checked. */
	private static $frame = null;
	/** @var array The values of the frame's two metas (head, end), given to the screen with the mark. */
	private static $says = array( 'head' => '', 'end' => '' );
	/** @var bool Whether the user was set to someone while the frame was measured. */
	private static $spoiled = false;
	/** @var bool Whether the page said, in its head, that it is measured. */
	private static $headed = false;

	/** Hooks, added when the plugin is loaded (before WordPress can ask who the user is). */
	public static function hooks() {
		add_filter( 'determine_current_user', array( __CLASS__, 'as_visitor' ), PHP_INT_MAX );
		add_action( 'set_current_user', array( __CLASS__, 'watch' ), PHP_INT_MAX );
		add_action( 'init', array( __CLASS__, 'maybe_start' ), 1 );
	}

	/**
	 * The frame of a page (the screen's request, checked: WGE_Exporter::ajax()): array( 'url' => the
	 * page's address with a mark for one request, 'head' and 'end' => the values the page's two metas
	 * will carry, new for each frame ); the cookie that goes with the mark is set in this answer. The
	 * screen takes a page only when its metas carry these values (a meta a post carries cannot).
	 *
	 * @param string $url The page's address.
	 * @return array
	 */
	public static function frame( $url ) {
		$mark   = bin2hex( random_bytes( 16 ) );
		$secret = bin2hex( random_bytes( 32 ) );
		$says   = array(
			'head' => bin2hex( random_bytes( 12 ) ),
			'end'  => bin2hex( random_bytes( 12 ) ),
		);
		set_transient(
			self::FRAME . '_' . $mark,
			array(
				'user'   => get_current_user_id(),
				'secret' => hash( 'sha256', $secret ),
				'head'   => $says['head'],
				'end'    => $says['end'],
			),
			self::FRAME_LIFE
		);
		self::cookie( self::FRAME . '_' . $mark, $secret, time() + self::FRAME_LIFE );
		return array( 'url' => add_query_arg( self::FRAME, $mark, remove_query_arg( self::ARGS, $url ) ) ) + $says;
	}

	/**
	 * Hooked on set_current_user: while a frame is measured, a user set to anyone but none spoils the page
	 * (another plugin decided the user again): it will not say it is measured.
	 */
	public static function watch() {
		if ( null !== self::$frame && 0 !== get_current_user_id() ) {
			self::$spoiled = true;
		}
	}

	/**
	 * Whether the page is still a visitor's, as it was when the mark was used.
	 *
	 * @return bool
	 */
	private static function visitor_all_along() {
		if ( 0 !== get_current_user_id() ) {
			self::$spoiled = true;
		}
		return ! self::$spoiled;
	}

	/**
	 * Hooked on determine_current_user: a frame's request with its cookie is a visitor's from the start.
	 * (Nothing here asks who the user is, or what they may: that would ask this filter again.)
	 *
	 * @param int|false $user_id The user WordPress found.
	 * @return int|false
	 */
	public static function as_visitor( $user_id ) {
		if ( null !== self::$frame || ! $user_id || ! self::frame_request() ) {
			return $user_id;
		}
		return self::claim( (int) $user_id ) ? 0 : $user_id;
	}

	/** Hooked on init: a frame's request measured. */
	public static function maybe_start() {
		if ( is_admin() || wp_doing_ajax() || ! isset( $_GET[ self::FRAME ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( null === self::$frame ) {
			// The user was set before this plugin could say (a plugin's own wp_set_current_user()):
			// checked here, and the user set to none.
			$user = get_current_user_id();
			if ( $user && self::frame_request() && self::claim( $user ) ) {
				wp_set_current_user( 0 );
			} elseif ( $user && WGE_Exporter::allowed() ) {
				self::refuse();
			} else {
				return;
			}
		} elseif ( 0 !== get_current_user_id() ) {
			// Set to someone between the mark's use and init: not measured as them.
			self::$spoiled = true;
		}
		// From here the page is written as a visitor sees it (what a classic theme's conversion wants), with
		// nothing of the signed-in administrator (their nonces, log-out and admin links, private posts),
		// and without the measuring's own arguments (so that the page's links to itself, such as its page
		// links, carry nothing of them on).
		self::forget();
		self::start();
	}

	/**
	 * Whether the request is a frame's: a page's GET with a mark.
	 *
	 * @return bool
	 */
	private static function frame_request() {
		return ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron()
			&& isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' === $_SERVER['REQUEST_METHOD']
			&& isset( $_GET[ self::FRAME ] ) && is_string( $_GET[ self::FRAME ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Uses up the frame's mark and cookie: whether they are this user's, as the first request gave them.
	 *
	 * @param int $user_id The user.
	 * @return bool
	 */
	private static function claim( $user_id ) {
		$mark = (string) $_GET[ self::FRAME ]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $mark ) ) {
			return false;
		}
		$name   = self::FRAME . '_' . $mark;
		$secret = isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? (string) $_COOKIE[ $name ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$data   = get_transient( $name );
		if ( '' === $secret || ! is_array( $data ) || ! isset( $data['user'], $data['secret'] ) || (int) $data['user'] !== $user_id || ! hash_equals( (string) $data['secret'], hash( 'sha256', $secret ) ) ) {
			return false;
		}
		delete_transient( $name );
		unset( $_COOKIE[ $name ] );
		if ( ! headers_sent() ) {
			self::cookie( $name, '', time() - 3600 );
		}
		self::$frame = $mark;
		self::$says  = array(
			'head' => isset( $data['head'] ) ? (string) $data['head'] : '',
			'end'  => isset( $data['end'] ) ? (string) $data['end'] : '',
		);
		// From here nothing of the request says who the user was: a plugin that reads the log-in cookie
		// itself (wp_validate_auth_cookie()) finds no one.
		self::forget_signed_in();
		return true;
	}

	/**
	 * The cookies of a signed-in user taken out of $_COOKIE and of the cookies' header: the log-in ones
	 * (AUTH_COOKIE, SECURE_AUTH_COOKIE, LOGGED_IN_COOKIE, and the test, user and password ones, by their
	 * constants and by WordPress's names), the user's settings, a protected post's password, a commenter's.
	 */
	private static function forget_signed_in() {
		$names = array();
		foreach ( array( 'AUTH_COOKIE', 'SECURE_AUTH_COOKIE', 'LOGGED_IN_COOKIE', 'TEST_COOKIE', 'USER_COOKIE', 'PASS_COOKIE' ) as $constant ) {
			if ( defined( $constant ) ) {
				$names[] = (string) constant( $constant );
			}
		}
		$signed = static function ( $name ) use ( $names ) {
			$name = trim( (string) $name );
			if ( in_array( $name, $names, true ) ) {
				return true;
			}
			foreach ( self::SIGNED_IN as $start ) {
				if ( 0 === strpos( $name, $start ) ) {
					return true;
				}
			}
			return false;
		};
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( $signed( $name ) ) {
				unset( $_COOKIE[ $name ] );
			}
		}
		if ( isset( $_SERVER['HTTP_COOKIE'] ) && is_string( $_SERVER['HTTP_COOKIE'] ) ) {
			$kept = array();
			foreach ( explode( ';', $_SERVER['HTTP_COOKIE'] ) as $pair ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				if ( ! $signed( explode( '=', $pair, 2 )[0] ) ) {
					$kept[] = $pair;
				}
			}
			$_SERVER['HTTP_COOKIE'] = ltrim( implode( ';', $kept ) );
		}
	}

	/** A mark without its cookie, to a user who may export: refused, never measured as them. */
	private static function refuse() {
		nocache_headers();
		wp_die(
			esc_html( '測定用のアドレスの有効期限が切れたか、正しくありません。エクスポートの画面から、もう一度お試しください。' ),
			'',
			array( 'response' => 403 )
		);
	}

	/**
	 * Sets the frame's cookie (HttpOnly, for this site's path).
	 *
	 * @param string $name    The name.
	 * @param string $value   The value.
	 * @param int    $expires When it ends.
	 */
	private static function cookie( $name, $value, $expires ) {
		$path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		setcookie(
			$name,
			$value,
			array(
				'expires'  => $expires,
				'path'     => '' === $path ? '/' : $path,
				'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * The measuring's arguments taken out of everything WordPress (or a theme, or a plugin) reads of the
	 * request: $_GET, $_REQUEST, the frame's cookie, and any value of $_SERVER that names them
	 * (QUERY_STRING, REQUEST_URI, REDIRECT_QUERY_STRING, HTTP_COOKIE, argv…), whatever its name.
	 */
	private static function forget() {
		foreach ( self::ARGS as $name ) {
			unset( $_GET[ $name ], $_REQUEST[ $name ] );
		}
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( 0 === strpos( (string) $name, self::FRAME ) ) {
				unset( $_COOKIE[ $name ] );
			}
		}
		foreach ( $_SERVER as $key => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$_SERVER[ $key ] = self::forget_in( (string) $key, $value );
		}
		self::forget_signed_in();
	}

	/**
	 * A value of $_SERVER without the measuring's arguments (an address's query, a query string, the
	 * cookies' header; a list, each of its values).
	 *
	 * @param string $key   Its name.
	 * @param mixed  $value The value.
	 * @return mixed
	 */
	private static function forget_in( $key, $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::forget_in( $key, $v );
			}
			return $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/wge_measure|_wpnonce|wge_frame/', $value ) ) {
			return $value;
		}
		if ( 'HTTP_COOKIE' === $key ) {
			$kept = array();
			foreach ( explode( ';', $value ) as $pair ) {
				if ( 0 !== strpos( ltrim( $pair ), self::FRAME ) ) {
					$kept[] = $pair;
				}
			}
			return ltrim( implode( ';', $kept ) );
		}
		$parts = explode( '?', $value, 2 );
		if ( isset( $parts[1] ) ) {
			$query = self::without( $parts[1], self::ARGS );
			return $parts[0] . ( '' === $query ? '' : '?' . $query );
		}
		return self::without( $value, self::ARGS );
	}

	/**
	 * A query string without the arguments of these names (as written, or percent-encoded).
	 *
	 * @param string $query The query string.
	 * @param array  $names The names.
	 * @return string
	 */
	private static function without( $query, array $names ) {
		$kept = array();
		foreach ( explode( '&', $query ) as $pair ) {
			$name = rawurldecode( explode( '=', $pair, 2 )[0] );
			if ( '' !== $pair && ! in_array( $name, $names, true ) ) {
				$kept[] = $pair;
			}
		}
		return implode( '&', $kept );
	}

	/**
	 * A mark's argument as the marks allow it (letters, digits and _ . : # -, 100 at most), or ''.
	 *
	 * @param mixed $name A menu's location, a widget area's or a widget's id.
	 * @return string
	 */
	public static function arg( $name ) {
		$name = preg_replace( '/[^A-Za-z0-9_.:#-]/', '-', (string) $name );
		return substr( (string) $name, 0, 100 );
	}

	/** The hooks of a measured page. */
	private static function start() {
		// What the page caches and optimizers known to WordPress read (WP Super Cache, W3 Total Cache,
		// WP Rocket, LiteSpeed Cache and others): not this page.
		foreach ( array( 'DONOTCACHEPAGE', 'DONOTCACHEOBJECT', 'DONOTCACHEDB', 'DONOTMINIFY', 'DONOTCDN' ) as $name ) {
			if ( ! defined( $name ) ) {
				define( $name, true );
			}
		}
		add_filter( 'show_admin_bar', '__return_false', PHP_INT_MAX );
		show_admin_bar( false );
		foreach ( array( 'edit_post_link', 'edit_comment_link', 'edit_term_link' ) as $link ) {
			add_filter( $link, '__return_empty_string', PHP_INT_MAX );
		}
		add_action(
			'send_headers',
			static function () {
				nocache_headers();
				header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			},
			PHP_INT_MAX
		);
		// For the export screen: the page was written in measuring, as a visitor's, from its head to the end
		// of its footer (the screen takes a page with both, carrying the values it was given with the mark,
		// the first in the head and the second in the body, and only then). Neither is written once the
		// user was set to someone on the way (watch()); the end only after the head. A theme that does not
		// call wp_footer() gives pages that are not measured. The head's first of wp_head: a plugin that
		// prints an element of the body in wp_head (the parser closes the head there) comes after it.
		add_action(
			'wp_head',
			static function () {
				if ( '' !== self::$says['head'] && self::visitor_all_along() ) {
					self::$headed = true;
					echo '<meta name="wge-measure" content="' . esc_attr( self::$says['head'] ) . '">' . "\n";
				}
			},
			PHP_INT_MIN
		);
		add_action(
			'wp_footer',
			static function () {
				if ( self::$headed && '' !== self::$says['end'] && self::visitor_all_along() ) {
					echo '<meta name="wge-measure-end" content="' . esc_attr( self::$says['end'] ) . '">' . "\n";
				}
			},
			PHP_INT_MAX
		);
		/**
		 * Whether a measured page carries the section marks (the plugin's tests measure a page without
		 * them too, to see that they change nothing).
		 *
		 * @param bool $marks Whether to write the marks.
		 */
		if ( ! apply_filters( 'wge_exporter_marks', true ) ) {
			return;
		}
		add_filter( 'the_content', array( __CLASS__, 'content' ), PHP_INT_MAX );
		add_filter( 'the_excerpt', array( __CLASS__, 'excerpt' ), PHP_INT_MAX );
		add_filter( 'wp_nav_menu', array( __CLASS__, 'menu' ), PHP_INT_MAX, 2 );
		add_filter( 'get_custom_logo', array( __CLASS__, 'logo' ), PHP_INT_MAX );
		add_filter( 'dynamic_sidebar_params', array( __CLASS__, 'widget' ), PHP_INT_MAX );
		add_action( 'dynamic_sidebar_before', array( __CLASS__, 'sidebar_before' ), PHP_INT_MAX, 2 );
		add_action( 'dynamic_sidebar_after', array( __CLASS__, 'sidebar_after' ), PHP_INT_MAX, 2 );
	}

	/**
	 * The post's content in the main loop.
	 *
	 * @param string $content The content.
	 * @return string
	 */
	public static function content( $content ) {
		if ( ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		return '<!-- wge:content -->' . $content . '<!-- /wge:content -->';
	}

	/**
	 * The post's excerpt in the main loop.
	 *
	 * @param string $excerpt The excerpt.
	 * @return string
	 */
	public static function excerpt( $excerpt ) {
		if ( ! in_the_loop() || ! is_main_query() ) {
			return $excerpt;
		}
		return '<!-- wge:excerpt -->' . $excerpt . '<!-- /wge:excerpt -->';
	}

	/**
	 * A menu, named by its location (or "#" and the menu's id when it has none).
	 *
	 * @param string   $html The menu's HTML.
	 * @param stdClass $args wp_nav_menu()'s arguments.
	 * @return string
	 */
	public static function menu( $html, $args ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		$name = '';
		if ( is_object( $args ) && ! empty( $args->theme_location ) ) {
			$name = self::arg( $args->theme_location );
		} elseif ( is_object( $args ) && ! empty( $args->menu ) ) {
			$menu = wp_get_nav_menu_object( $args->menu );
			$name = $menu ? '#' . (int) $menu->term_id : '';
		}
		if ( '' === $name ) {
			return $html;
		}
		return '<!-- wge:menu ' . $name . ' -->' . $html . '<!-- /wge:menu -->';
	}

	/**
	 * The site's logo.
	 *
	 * @param string $html The logo's HTML.
	 * @return string
	 */
	public static function logo( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		return '<!-- wge:logo -->' . $html . '<!-- /wge:logo -->';
	}

	/**
	 * Each widget of a widget area.
	 *
	 * @param array $params The widget's display parameters.
	 * @return array
	 */
	public static function widget( $params ) {
		if ( ! isset( $params[0]['widget_id'] ) || ! is_array( $params[0] ) ) {
			return $params;
		}
		$id = self::arg( $params[0]['widget_id'] );
		if ( '' === $id ) {
			return $params;
		}
		$params[0]['before_widget'] = '<!-- wge:widget ' . $id . ' -->' . ( isset( $params[0]['before_widget'] ) ? $params[0]['before_widget'] : '' );
		$params[0]['after_widget']  = ( isset( $params[0]['after_widget'] ) ? $params[0]['after_widget'] : '' ) . '<!-- /wge:widget -->';
		return $params;
	}

	/**
	 * Before a widget area that has widgets.
	 *
	 * @param int|string $index       The area's id.
	 * @param bool       $has_widgets Whether it has widgets.
	 */
	public static function sidebar_before( $index, $has_widgets = true ) {
		$id = self::arg( $index );
		if ( $has_widgets && '' !== $id ) {
			echo '<!-- wge:sidebar ' . esc_html( $id ) . ' -->';
		}
	}

	/**
	 * After a widget area that has widgets.
	 *
	 * @param int|string $index       The area's id.
	 * @param bool       $has_widgets Whether it has widgets.
	 */
	public static function sidebar_after( $index, $has_widgets = true ) {
		if ( $has_widgets && '' !== self::arg( $index ) ) {
			echo '<!-- /wge:sidebar -->';
		}
	}
}
