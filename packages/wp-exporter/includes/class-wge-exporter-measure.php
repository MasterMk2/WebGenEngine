<?php
/**
 * A page of the site as it is measured (docs/design/classic-theme-import.md §1.4.3): asked for with
 * ?wge_measure=1 and a nonce by the export screen's iframe, by a user who may export. Then, and only
 * then, the page is written without the admin bar and the edit links, is not cached, and carries the
 * section marks: HTML comments around WordPress's output, which change nothing of how the page looks
 * and tell WGE where the content, the menus, the widgets and the logo are.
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

	/** The nonce's action. */
	const NONCE = 'wge_measure';

	/** Hooked on init: marks the page when the request is the export screen's. */
	public static function maybe_start() {
		if ( is_admin() || wp_doing_ajax() || ! isset( $_GET['wge_measure'], $_GET['_wpnonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) || ! WGE_Exporter::allowed() ) {
			return;
		}
		self::start();
	}

	/**
	 * The address the export screen opens to measure a page.
	 *
	 * @param string $url The page's address.
	 * @return string
	 */
	public static function url( $url ) {
		return add_query_arg(
			array(
				'wge_measure' => '1',
				'_wpnonce'    => wp_create_nonce( self::NONCE ),
			),
			$url
		);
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
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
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
				header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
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
