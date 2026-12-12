<?php
/**
 * The site as WordPress knows it (docs/design/classic-theme-import.md §1.4.1, §1.4.2): site/site.json
 * (the site's name and settings, the theme, its logo and icon, the theme's settings for how the site
 * looks, the additional CSS, the pages measured), site/menus.json (the menus' locations, the menus and
 * their items) and site/widgets.json (the widget areas and their widgets' settings for what they show).
 * Read from WordPress, never inferred.
 *
 * Themes and widgets keep other things in their settings too (API keys, tokens, addresses of services),
 * so only what is listed here is written: WordPress's own settings of the logo, header and background
 * (MODS), and for each kind of WordPress's own widgets what it shows (WIDGET_FIELDS); a widget of
 * another kind is written without its settings.
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The site's JSON files.
 */
class WGE_Exporter_Site {

	/** Theme features said in site.json (current_theme_supports). */
	const FEATURES = array( 'custom-logo', 'custom-header', 'custom-background', 'menus', 'widgets', 'post-thumbnails', 'title-tag', 'html5', 'responsive-embeds', 'align-wide', 'wp-block-styles', 'editor-styles', 'block-templates' );
	/** The post types written in site.json at most (acf-core.mjs reads as many: LIMITS.postTypes). */
	const POST_TYPES = 200;
	/** The theme's settings written: WordPress's own, for how the site looks. */
	const MODS = array( 'custom_logo', 'header_textcolor', 'header_image', 'header_image_data', 'background_color', 'background_image', 'background_image_thumb', 'background_preset', 'background_size', 'background_repeat', 'background_attachment', 'background_position_x', 'background_position_y' );
	/** Of the header image's data, what is written. */
	const HEADER_IMAGE = array( 'url', 'thumbnail_url', 'width', 'height', 'attachment_id', 'alt_text' );
	/** For each kind of WordPress's own widgets, the settings written: what it shows. */
	const WIDGET_FIELDS = array(
		'text'            => array( 'title', 'text', 'filter', 'visual' ),
		'custom_html'     => array( 'title', 'content' ),
		'block'           => array( 'content' ),
		'recent-posts'    => array( 'title', 'number', 'show_date' ),
		'recent-comments' => array( 'title', 'number' ),
		'categories'      => array( 'title', 'count', 'hierarchical', 'dropdown' ),
		'archives'        => array( 'title', 'count', 'dropdown' ),
		'nav_menu'        => array( 'title', 'nav_menu' ),
		'pages'           => array( 'title', 'sortby' ),
		'search'          => array( 'title' ),
		'meta'            => array( 'title' ),
		'calendar'        => array( 'title' ),
		'tag_cloud'       => array( 'title', 'taxonomy', 'count' ),
		'media_image'     => array( 'title', 'attachment_id', 'url', 'alt', 'caption', 'size', 'width', 'height', 'link_type', 'link_url', 'image_title' ),
		'media_gallery'   => array( 'title', 'columns', 'size' ),
		'media_video'     => array( 'title' ),
		'media_audio'     => array( 'title' ),
		'rss'             => array( 'title', 'items', 'show_summary', 'show_author', 'show_date' ),
	);

	/**
	 * Of a set of settings, those named, and only their plain values (no lists, no nested sets).
	 *
	 * @param mixed $values The settings.
	 * @param array $keep   The names to keep.
	 * @return stdClass
	 */
	private static function pick( $values, array $keep ) {
		$out = new stdClass();
		foreach ( $keep as $key ) {
			if ( is_array( $values ) && array_key_exists( $key, $values ) && ( is_scalar( $values[ $key ] ) || null === $values[ $key ] ) ) {
				$out->$key = WGE_Exporter::plain( $values[ $key ] );
			}
		}
		return $out;
	}

	/**
	 * A menu item's address as WGE takes it: of the schemes http, https, mailto and tel, or none (a path,
	 * "#…"); 2,048 characters at most; else ''.
	 *
	 * @param string $url The address.
	 * @return string
	 */
	private static function link( $url ) {
		$bare = (string) preg_replace( '/[\x00-\x20\x7f]+/', '', $url );
		if ( strlen( $url ) > 2048 || ( preg_match( '/^([a-z][a-z0-9+.-]*):/i', $bare, $m ) && ! in_array( strtolower( $m[1] ), array( 'http', 'https', 'mailto', 'tel' ), true ) ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * The theme's settings written (MODS).
	 *
	 * @return stdClass
	 */
	public static function mods() {
		$mods = get_theme_mods();
		$out  = self::pick( is_array( $mods ) ? $mods : array(), self::MODS );
		if ( is_array( $mods ) && isset( $mods['header_image_data'] ) ) {
			$data                   = is_object( $mods['header_image_data'] ) ? get_object_vars( $mods['header_image_data'] ) : $mods['header_image_data'];
			$out->header_image_data = self::pick( $data, self::HEADER_IMAGE );
		}
		return $out;
	}

	/**
	 * Writes site.json, menus.json and widgets.json.
	 *
	 * @param WGE_Exporter_Job $job The job.
	 */
	public static function write( WGE_Exporter_Job $job ) {
		$job->write( 'site/site.json', WGE_Exporter::json( self::site( $job->state['pages'] ) ) );
		$job->write( 'site/menus.json', WGE_Exporter::json( self::menus() ) );
		$job->write( 'site/widgets.json', WGE_Exporter::json( self::widgets() ) );
	}

	/**
	 * The theme: name, version, folder, parent's folder, parent's name, whether a block theme.
	 *
	 * @return array
	 */
	public static function theme() {
		$theme  = wp_get_theme();
		$parent = $theme->parent();
		return array(
			'name'       => (string) $theme->get( 'Name' ),
			'version'    => substr( (string) $theme->get( 'Version' ), 0, 50 ),
			'stylesheet' => (string) get_stylesheet(),
			'template'   => (string) get_template(),
			'parent'     => $parent ? (string) $parent->get( 'Name' ) : null,
			'block'      => function_exists( 'wp_is_block_theme' ) ? (bool) wp_is_block_theme() : false,
		);
	}

	/**
	 * A page as site.json says it: { id, title, url } (id 0 for a list), or null.
	 *
	 * @param int $id A page's id.
	 * @return array|null
	 */
	private static function page_ref( $id ) {
		$id = (int) $id;
		if ( $id <= 0 || ! get_post( $id ) ) {
			return null;
		}
		return array(
			'id'    => $id,
			'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'url'   => (string) get_permalink( $id ),
		);
	}

	/**
	 * An attachment as an image: { id, url, width, height, alt }, or null.
	 *
	 * @param int $id The attachment's id.
	 * @return array|null
	 */
	private static function image( $id ) {
		$id  = (int) $id;
		$src = $id > 0 ? wp_get_attachment_image_src( $id, 'full' ) : false;
		if ( ! $src || ! preg_match( '#^https?://#', (string) $src[0] ) ) {
			return null;
		}
		return array(
			'id'     => $id,
			'url'    => (string) $src[0],
			'width'  => (int) $src[1],
			'height' => (int) $src[2],
			'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		);
	}

	/**
	 * site.json.
	 *
	 * @param array $pages The pages chosen to measure: kind => { id, title, url }.
	 * @return array
	 */
	public static function site( $pages ) {
		$theme             = self::theme();
		$theme['supports'] = array_values( array_filter( self::FEATURES, 'current_theme_supports' ) );
		$css               = function_exists( 'wp_get_custom_css' ) ? (string) wp_get_custom_css() : '';
		$show              = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) > 0 ? 'page' : 'posts';
		$chosen            = new stdClass();
		foreach ( (array) $pages as $kind => $page ) {
			$chosen->$kind = $page;
		}
		return array(
			'version'      => 1,
			'name'         => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'tagline'      => html_entity_decode( (string) get_bloginfo( 'description' ), ENT_QUOTES, 'UTF-8' ),
			'home'         => home_url(),
			'siteurl'      => site_url(),
			'language'     => (string) get_bloginfo( 'language' ),
			'timezone'     => function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : (string) get_option( 'timezone_string' ),
			'charset'      => (string) get_bloginfo( 'charset' ),
			'front'        => array(
				'show'  => $show,
				'page'  => 'page' === $show ? self::page_ref( get_option( 'page_on_front' ) ) : null,
				'posts' => self::page_ref( get_option( 'page_for_posts' ) ),
			),
			'postsPerPage' => max( 0, min( 10000, (int) get_option( 'posts_per_page' ) ) ),
			'permalinks'   => (string) get_option( 'permalink_structure' ),
			'logo'         => self::image( get_theme_mod( 'custom_logo' ) ),
			'icon'         => self::image( get_option( 'site_icon' ) ),
			'theme'        => $theme,
			'mods'         => self::mods(),
			'customCss'    => strlen( $css ) > 1000000 ? '' : $css,
			'pages'        => $chosen,
			'postTypes'    => self::post_types(),
			'blogPublic'   => self::blog_public(),
		);
	}

	/**
	 * Whether the site lets search engines in (docs/design/wp-plugin-data.md §10.1, site.json's
	 * blogPublic): 0 when Settings > Reading discourages them (blog_public "0"; a privacy plugin's "-1"
	 * or "-2" too), else 1. WGE then leaves out the SEO plugins' noindex written out for each post, which
	 * may say only this (wp-import.md §12.9).
	 *
	 * @return int
	 */
	public static function blog_public() {
		return (int) get_option( 'blog_public', '1' ) < 1 ? 0 : 1;
	}

	/**
	 * The post types registered for the public, not WordPress's own (docs/design/wp-plugin-data.md §10.1):
	 * each one's name, its label (its plural name, as WordPress's screens show it), whether it has a list
	 * (has_archive) and the list's path from the home address ("/product/", each segment percent-encoded),
	 * or null when the list's address is not a path of the site (plain permalinks: ?post_type=). Read from
	 * what is registered, so a type made with Custom Post Type UI, a theme or code is the same; no
	 * plugin's settings are read. POST_TYPES at most.
	 *
	 * @return array
	 */
	public static function post_types() {
		$out  = array();
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = '' === $home ? '/' : trailingslashit( $home );
		foreach ( get_post_types( array( 'public' => true, '_builtin' => false ), 'objects' ) as $name => $type ) {
			if ( count( $out ) >= self::POST_TYPES ) {
				break;
			}
			if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9_-]{1,20}$/', $name ) || ! is_object( $type ) ) {
				continue;
			}
			$label = isset( $type->labels->name ) && is_string( $type->labels->name ) && '' !== $type->labels->name ? $type->labels->name : ( isset( $type->label ) ? (string) $type->label : '' );
			$label = (string) wp_check_invalid_utf8( html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ), true );
			$out[] = array(
				'name'       => $name,
				'label'      => strlen( $label ) > 1000 ? '' : $label,
				'hasArchive' => ! empty( $type->has_archive ),
				'archive'    => empty( $type->has_archive ) ? null : self::archive_path( get_post_type_archive_link( $name ), $home ),
			);
		}
		return $out;
	}

	/**
	 * A list's address as a path from the home address's ("/product/"), its segments percent-encoded
	 * (a Japanese slug is read by WGE as what it is: not a page's path, said), or null when it is not one
	 * (another host, a query, longer than 200 characters, a segment that decoded starts with "." or has
	 * "/", "\", "%", "?", "#", a space or a control character, or is not UTF-8): what WGE's check of
	 * site.json would refuse is never written (the review of #207).
	 *
	 * @param mixed  $link The list's address (get_post_type_archive_link).
	 * @param string $home The home address's path, ending with "/".
	 * @return string|null
	 */
	public static function archive_path( $link, $home ) {
		if ( ! is_string( $link ) || '' === $link ) {
			return null;
		}
		$parts     = wp_parse_url( $link );
		$home_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( ! is_array( $parts ) || isset( $parts['query'] ) || ! isset( $parts['path'] ) || strtolower( (string) ( $parts['host'] ?? '' ) ) !== strtolower( $home_host ) ) {
			return null;
		}
		$path = trailingslashit( (string) $parts['path'] );
		if ( 0 !== strpos( $path, $home ) ) {
			return null;
		}
		$segments = array();
		foreach ( explode( '/', substr( $path, strlen( $home ) ) ) as $segment ) {
			$segment = rawurldecode( $segment );
			if ( '' !== $segment && ( '.' === $segment[0] || 1 !== preg_match( '//u', $segment ) || 1 === preg_match( '#[\x00-\x20\x7f/\\\\%?\#]#', $segment ) ) ) {
				return null;
			}
			if ( '' !== $segment ) {
				$segments[] = str_replace( '~', '%7E', rawurlencode( $segment ) );
			}
		}
		$out = '/' . implode( '/', $segments ) . ( array() === $segments ? '' : '/' );
		return strlen( $out ) <= 200 && '/' !== $out ? $out : null;
	}

	/**
	 * menus.json.
	 *
	 * @return array
	 */
	public static function menus() {
		$menus = array();
		$ids   = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			$items = array();
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id, array( 'update_post_term_cache' => false ) ) as $item ) {
				$items[] = array(
					'id'          => (int) $item->ID,
					'parent'      => (int) $item->menu_item_parent,
					'order'       => (int) $item->menu_order,
					'title'       => html_entity_decode( (string) $item->title, ENT_QUOTES, 'UTF-8' ),
					'url'         => self::link( (string) $item->url ),
					'type'        => (string) $item->type,
					'object'      => (string) $item->object,
					'objectId'    => (int) $item->object_id,
					'target'      => (string) $item->target,
					'classes'     => array_values( array_filter( array_map( 'strval', (array) $item->classes ) ) ),
					'attrTitle'   => (string) $item->attr_title,
					'description' => (string) $item->description,
					'xfn'         => (string) $item->xfn,
				);
			}
			// A parent the menu does not have (an item deleted) is the top.
			$own = array();
			foreach ( $items as $item ) {
				$own[ $item['id'] ] = true;
			}
			foreach ( $items as $i => $item ) {
				if ( ! isset( $own[ $item['parent'] ] ) || $item['parent'] === $item['id'] ) {
					$items[ $i ]['parent'] = 0;
				}
			}
			$menus[]                     = array(
				'id'    => (int) $menu->term_id,
				'name'  => (string) $menu->name,
				'slug'  => (string) $menu->slug,
				'items' => $items,
			);
			$ids[ (int) $menu->term_id ] = true;
		}
		$set       = get_nav_menu_locations();
		$locations = array();
		foreach ( get_registered_nav_menus() as $location => $label ) {
			$name = WGE_Exporter_Measure::arg( $location );
			if ( '' === $name ) {
				continue;
			}
			$menu        = isset( $set[ $location ] ) ? (int) $set[ $location ] : 0;
			$locations[] = array(
				'location' => $name,
				'key'      => (string) $location,
				'label'    => (string) $label,
				'menu'     => isset( $ids[ $menu ] ) ? $menu : null,
			);
		}
		return array(
			'version'   => 1,
			'locations' => $locations,
			'menus'     => $menus,
		);
	}

	/**
	 * widgets.json.
	 *
	 * @return array
	 */
	public static function widgets() {
		global $wp_registered_sidebars, $wp_registered_widgets;
		$sidebars = wp_get_sidebars_widgets();
		$areas    = array();
		$seen     = array();
		foreach ( (array) $wp_registered_sidebars as $id => $sidebar ) {
			$area_id = WGE_Exporter_Measure::arg( $id );
			if ( '' === $area_id ) {
				continue;
			}
			$widgets = array();
			foreach ( isset( $sidebars[ $id ] ) ? (array) $sidebars[ $id ] : array() as $widget_id ) {
				$wid = WGE_Exporter_Measure::arg( $widget_id );
				if ( '' === $wid || isset( $seen[ $wid ] ) ) {
					continue;
				}
				$seen[ $wid ] = true;
				$base         = _get_widget_id_base( (string) $widget_id );
				$number       = (int) substr( (string) $widget_id, strlen( $base ) + 1 );
				$all          = get_option( 'widget_' . $base );
				// What a widget of WordPress's own kinds shows, and nothing of another kind's.
				$fields       = array_key_exists( $base, self::WIDGET_FIELDS ) ? self::WIDGET_FIELDS[ $base ] : null;
				$settings     = null !== $fields && is_array( $all ) && isset( $all[ $number ] ) && is_array( $all[ $number ] ) ? self::pick( $all[ $number ], $fields ) : null;
				$widgets[]    = array(
					'id'       => $wid,
					'type'     => substr( (string) $base, 0, 100 ),
					'name'     => isset( $wp_registered_widgets[ $widget_id ]['name'] ) ? (string) $wp_registered_widgets[ $widget_id ]['name'] : (string) $base,
					'mark'     => 'widget ' . $wid,
					'settings' => $settings,
				);
			}
			$areas[] = array(
				'id'          => $area_id,
				'name'        => isset( $sidebar['name'] ) ? (string) $sidebar['name'] : $area_id,
				'description' => isset( $sidebar['description'] ) ? (string) $sidebar['description'] : '',
				'widgets'     => $widgets,
			);
		}
		return array(
			'version'  => 1,
			'areas'    => $areas,
			'inactive' => isset( $sidebars['wp_inactive_widgets'] ) ? count( (array) $sidebars['wp_inactive_widgets'] ) : 0,
		);
	}
}
