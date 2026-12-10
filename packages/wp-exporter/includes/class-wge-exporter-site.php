<?php
/**
 * The site as WordPress knows it (docs/design/classic-theme-import.md §1.4.1, §1.4.2): site/site.json
 * (the site's name and settings, the theme, its logo and icon, the theme's settings, the additional
 * CSS, the pages measured), site/menus.json (the menus' locations, the menus and their items) and
 * site/widgets.json (the widget areas and their widgets' settings). Read from WordPress, never inferred.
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
	/** The theme's settings not written (written elsewhere, or WordPress's bookkeeping). */
	const MODS_LEFT = array( 'nav_menu_locations', 'sidebars_widgets', 'custom_css_post_id' );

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
		$mods              = get_theme_mods();
		$mods              = is_array( $mods ) ? array_diff_key( $mods, array_flip( self::MODS_LEFT ) ) : array();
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
			'mods'         => WGE_Exporter::map( $mods ),
			'customCss'    => strlen( $css ) > 1000000 ? '' : $css,
			'pages'        => $chosen,
		);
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
					'url'         => substr( (string) $item->url, 0, 2048 ),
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
				$settings     = is_array( $all ) && isset( $all[ $number ] ) && is_array( $all[ $number ] ) ? WGE_Exporter::map( $all[ $number ] ) : null;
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
