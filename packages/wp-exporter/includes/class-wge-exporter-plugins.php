<?php
/**
 * The major plugins' data (docs/design/classic-theme-import.md §1.5): plugins/yoast.json (Yoast SEO's
 * titles and descriptions as it writes them, and its templates), plugins/cf7.json (Contact Form 7's
 * forms with their settings, unserialized) and plugins/acf.json (ACF's field groups as its own export
 * writes them, those registered in code included). Each only when its plugin is active. WordPress keeps
 * the settings of Contact Form 7 and ACF serialized by PHP; here they become JSON, so WGE never reads
 * PHP's serialization.
 *
 * Contact Form 7's notification settings carry the addresses mail goes to and comes from: they are
 * written, as a form cannot be moved without them.
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugins' JSON files.
 */
class WGE_Exporter_Plugins {

	/** Yoast's posts read at a time. */
	const YOAST_BATCH = 100;

	/**
	 * Which of the plugins are active.
	 *
	 * @return array e.g. array( 'yoast', 'cf7' ).
	 */
	public static function active() {
		$out = array();
		if ( defined( 'WPSEO_VERSION' ) ) {
			$out[] = 'yoast';
		}
		if ( class_exists( 'WPCF7_ContactForm' ) ) {
			$out[] = 'cf7';
		}
		if ( function_exists( 'acf_get_field_groups' ) ) {
			$out[] = 'acf';
		}
		return $out;
	}

	/**
	 * Writes the next part of yoast.json from $offset (plugins/yoast.part, a line of JSON a post); at
	 * the end, yoast.json. Returns the next offset, or null when done.
	 *
	 * @param WGE_Exporter_Job $job    The job.
	 * @param int              $offset How many posts are written.
	 * @return int|null|WP_Error An error when the part cannot be written or read back whole.
	 */
	public static function write_yoast( WGE_Exporter_Job $job, $offset ) {
		$part = 'plugins/yoast.part';
		if ( 0 === $offset ) {
			$job->delete( $part );
		}
		$ids   = get_posts(
			array(
				'post_type'        => array( 'post', 'page' ),
				'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'posts_per_page'   => self::YOAST_BATCH,
				'offset'           => $offset,
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		);
		$lines = '';
		foreach ( $ids as $id ) {
			$post = self::yoast_post( (int) $id );
			if ( null !== $post ) {
				$lines .= wp_json_encode( $post, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
			}
		}
		$broken = new WP_Error( 'wge-write', 'Yoast SEO のデータを書き込めませんでした。もう一度エクスポートしてください。' );
		if ( '' !== $lines ) {
			$add = $job->open( $part, 'ab' );
			if ( false === $add ) {
				return $broken;
			}
			$add->write( $lines );
			if ( ! $add->close() ) {
				return $broken;
			}
		}
		if ( count( $ids ) === self::YOAST_BATCH ) {
			return $offset + count( $ids );
		}
		$posts = array();
		$in    = $job->reader( $part );
		while ( false !== $in && false !== ( $line = $in->line() ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$line = rtrim( $line, "\n" );
			if ( '' !== $line ) {
				$posts[] = json_decode( $line, true );
			}
		}
		if ( false !== $in ) {
			$failed = $in->failed();
			$in->close();
			if ( $failed ) {
				return $broken;
			}
		}
		$job->delete( $part );
		$titles = get_option( 'wpseo_titles' );
		$job->write(
			'plugins/yoast.json',
			WGE_Exporter::json(
				array(
					'version' => 1,
					'plugin'  => substr( (string) WPSEO_VERSION, 0, 50 ),
					'titles'  => WGE_Exporter::map( is_array( $titles ) ? $titles : array() ),
					'posts'   => $posts,
				)
			)
		);
		return null;
	}

	/**
	 * A post's title and description as Yoast writes them (its variables replaced), or null.
	 *
	 * @param int $id The post's id.
	 * @return array|null
	 */
	private static function yoast_post( $id ) {
		$title       = '';
		$description = '';
		$noindex     = false;
		$canonical   = '';
		try {
			$meta = function_exists( 'YoastSEO' ) ? YoastSEO()->meta->for_post( $id ) : false;
			if ( $meta ) {
				$title       = (string) $meta->title;
				$description = (string) $meta->description;
				$robots      = (array) $meta->robots;
				$noindex     = isset( $robots['index'] ) && 'noindex' === $robots['index'];
				$canonical   = (string) $meta->canonical;
			}
		} catch ( Throwable $e ) {
			$meta = false;
		}
		if ( ! $meta && class_exists( 'WPSEO_Meta' ) ) {
			$title       = (string) WPSEO_Meta::get_value( 'title', $id );
			$description = (string) WPSEO_Meta::get_value( 'metadesc', $id );
			$noindex     = '1' === (string) WPSEO_Meta::get_value( 'meta-robots-noindex', $id );
		}
		return array(
			'id'          => $id,
			'type'        => (string) get_post_type( $id ),
			'title'       => substr( $title, 0, 10000 ),
			'description' => substr( $description, 0, 10000 ),
			'noindex'     => $noindex,
			'canonical'   => strlen( $canonical ) <= 2048 ? $canonical : '',
		);
	}

	/**
	 * Writes cf7.json.
	 *
	 * @param WGE_Exporter_Job $job The job.
	 */
	public static function write_cf7( WGE_Exporter_Job $job ) {
		$forms = array();
		foreach ( WPCF7_ContactForm::find( array( 'posts_per_page' => -1 ) ) as $form ) {
			$properties = WGE_Exporter::map( (array) $form->get_properties() );
			// The mails and the messages are objects, even when empty.
			foreach ( array( 'mail', 'mail_2', 'messages' ) as $key ) {
				if ( isset( $properties->$key ) && is_array( $properties->$key ) ) {
					$properties->$key = (object) $properties->$key;
				}
			}
			$forms[] = array(
				'id'         => (int) $form->id(),
				'title'      => (string) $form->title(),
				'slug'       => (string) $form->name(),
				'locale'     => (string) $form->locale(),
				'hash'       => method_exists( $form, 'hash' ) ? (string) $form->hash() : '',
				'shortcode'  => method_exists( $form, 'shortcode' ) ? substr( (string) $form->shortcode(), 0, 2000 ) : '',
				'properties' => $properties,
			);
		}
		$job->write(
			'plugins/cf7.json',
			WGE_Exporter::json(
				array(
					'version' => 1,
					'plugin'  => defined( 'WPCF7_VERSION' ) ? substr( (string) WPCF7_VERSION, 0, 50 ) : '',
					'forms'   => $forms,
				)
			)
		);
	}

	/**
	 * Writes acf.json: the field groups as ACF's export writes them, and ACF's post types and
	 * taxonomies (ACF 6.1 and later).
	 *
	 * @param WGE_Exporter_Job $job The job.
	 */
	public static function write_acf( WGE_Exporter_Job $job ) {
		$groups = array();
		foreach ( (array) acf_get_field_groups() as $group ) {
			$group['fields'] = (array) acf_get_fields( $group );
			if ( function_exists( 'acf_prepare_field_group_for_export' ) ) {
				$group = acf_prepare_field_group_for_export( $group );
			}
			$groups[] = WGE_Exporter::map( $group );
		}
		$out = array(
			'version'    => 1,
			'plugin'     => defined( 'ACF_VERSION' ) ? substr( (string) ACF_VERSION, 0, 50 ) : '',
			'groups'     => $groups,
			'postTypes'  => array(),
			'taxonomies' => array(),
		);
		$internal = array(
			'postTypes'  => array( 'acf_get_acf_post_types', 'acf-post-type' ),
			'taxonomies' => array( 'acf_get_acf_taxonomies', 'acf-taxonomy' ),
		);
		foreach ( $internal as $key => $how ) {
			if ( ! function_exists( $how[0] ) ) {
				continue;
			}
			foreach ( (array) call_user_func( $how[0] ) as $item ) {
				if ( function_exists( 'acf_prepare_internal_post_type_for_export' ) ) {
					$item = acf_prepare_internal_post_type_for_export( $item, $how[1] );
				}
				$out[ $key ][] = WGE_Exporter::map( (array) $item );
			}
		}
		$job->write( 'plugins/acf.json', WGE_Exporter::json( $out ) );
	}
}
