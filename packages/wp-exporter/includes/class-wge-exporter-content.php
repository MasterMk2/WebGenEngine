<?php
/**
 * The site's content as WXR files, split, and the table of their items (docs/design/
 * classic-theme-import.md §1.4.2, §1.4.5).
 *
 * WordPress writes each file (export_wp(), as "Tools → Export" with "All content"), its output taken
 * into the file instead of the response. export_wp() has no argument for a range of posts, so while it
 * runs, its one query for the posts' ids (the snapshot, "SELECT ID FROM {posts} … WHERE …") is
 * replaced by one for the ids of the file. Everything else is WordPress's own: the authors of those
 * posts, every category, tag and term, the postmeta, the comments with their authors' addresses (as
 * WordPress's own export has them; WGE does not read them).
 *
 * A file holds a part of the posts in the order of their ids: at most CHUNK_ITEMS of them, and about
 * CHUNK_BYTES of content, so that each stays well under what WGE's import screen takes (about 6 MiB
 * by default; wp-import.md §6.1). With them go the attachments they use (their own, and their featured
 * images), and every reusable block (WGE expands those from the same file). content/links.json lists
 * every item with the file it is in, so that WGE can give a link to an item of another file its new
 * address.
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The WXR files and links.json.
 */
class WGE_Exporter_Content {

	/** At most this many items (attachments and reusable blocks not counted) in a file. */
	const CHUNK_ITEMS = 300;
	/** About this much content in a file, in bytes. */
	const CHUNK_BYTES = 3000000;
	/** Items read for links.json at a time. */
	const LINKS_BATCH = 1000;

	/** @var string|null The ids the next snapshot query is given, while export_wp() runs. */
	private static $ids = null;

	/**
	 * Which items go in which file: plan.json, { files: [[id…]…], home: {id: file} } (file from 1).
	 *
	 * @param WGE_Exporter_Job $job The job.
	 * @return int How many files.
	 */
	public static function plan( WGE_Exporter_Job $job ) {
		global $wpdb;
		$types = array_values( get_post_types( array( 'can_export' => true ) ) );
		$rows  = array();
		if ( array() !== $types ) {
			$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_parent, LENGTH(post_content) AS bytes FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status != 'auto-draft' ORDER BY ID", $types ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}
		/**
		 * At most how many items (attachments and reusable blocks not counted) go in one WXR file.
		 *
		 * @param int $items CHUNK_ITEMS.
		 */
		$most        = max( 1, (int) apply_filters( 'wge_exporter_chunk_items', self::CHUNK_ITEMS ) );
		$files       = array( array() );
		$attachments = array();
		$blocks      = array();
		$bytes       = 0;
		$home        = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['ID'];
			if ( 'attachment' === $row['post_type'] ) {
				$attachments[ $id ] = (int) $row['post_parent'];
				continue;
			}
			if ( 'wp_block' === $row['post_type'] ) {
				$blocks[] = $id;
				continue;
			}
			$last = count( $files ) - 1;
			if ( count( $files[ $last ] ) >= $most || ( array() !== $files[ $last ] && $bytes + (int) $row['bytes'] > self::CHUNK_BYTES ) ) {
				$files[] = array();
				$bytes   = 0;
				++$last;
			}
			$files[ $last ][] = $id;
			$bytes           += (int) $row['bytes'];
			$home[ $id ]      = $last + 1;
		}
		// The attachments: with their post, with the posts whose featured image they are, or else in
		// the first file.
		$used = array();
		foreach ( $files as $i => $ids ) {
			if ( array() === $ids ) {
				continue;
			}
			$in     = implode( ',', array_map( 'intval', $ids ) );
			$thumbs = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND post_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			$own    = array_flip( $ids );
			$add    = array();
			foreach ( $attachments as $a => $parent ) {
				if ( isset( $own[ $parent ] ) ) {
					$add[ $a ] = true;
				}
			}
			foreach ( $thumbs as $t ) {
				if ( isset( $attachments[ (int) $t ] ) ) {
					$add[ (int) $t ] = true;
				}
			}
			foreach ( array_keys( $add ) as $a ) {
				$files[ $i ][] = $a;
				$used[ $a ]    = true;
				if ( ! isset( $home[ $a ] ) ) {
					$home[ $a ] = $i + 1;
				}
			}
		}
		foreach ( array_keys( $attachments ) as $a ) {
			if ( ! isset( $used[ $a ] ) ) {
				$files[0][] = $a;
				$home[ $a ] = 1;
			}
		}
		foreach ( $files as $i => $ids ) {
			$files[ $i ] = array_merge( $ids, $blocks );
		}
		foreach ( $blocks as $b ) {
			$home[ $b ] = 1;
		}
		$job->write( 'plan.json', wp_json_encode( array( 'files' => $files, 'home' => $home ) ) );
		return count( $files );
	}

	/**
	 * The plan (plan.json).
	 *
	 * @param WGE_Exporter_Job $job The job.
	 * @return array|WP_Error An error when it cannot be read (never an empty plan to go on with).
	 */
	public static function read_plan( WGE_Exporter_Job $job ) {
		$text = $job->read( 'plan.json' );
		$plan = is_string( $text ) ? json_decode( $text, true ) : null;
		if ( ! is_array( $plan ) || ! isset( $plan['files'], $plan['home'] ) || ! is_array( $plan['files'] ) || ! is_array( $plan['home'] ) ) {
			return new WP_Error( 'wge-plan', 'エクスポートの途中のデータ（計画）を読めませんでした。もう一度エクスポートしてください。' );
		}
		return $plan;
	}

	/**
	 * Writes one WXR file (content/wxr-NNN.xml) of the plan.
	 *
	 * @param WGE_Exporter_Job $job   The job.
	 * @param int              $index The file's index (from 0).
	 * @return true|WP_Error
	 */
	public static function write_file( WGE_Exporter_Job $job, $index ) {
		$plan = self::read_plan( $job );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$ids  = isset( $plan['files'][ $index ] ) ? array_map( 'intval', $plan['files'][ $index ] ) : array();
		$name = sprintf( 'content/wxr-%03d.xml', $index + 1 );
		$out  = $job->open( $name, 'wb' );
		if ( false === $out ) {
			return new WP_Error( 'wge-write', 'WordPress のエクスポートファイルを書き込めませんでした。' );
		}
		require_once ABSPATH . 'wp-admin/includes/export.php';
		self::$ids = array() === $ids ? '0' : implode( ',', $ids );
		add_filter( 'query', array( __CLASS__, 'snapshot' ) );
		ob_start(
			static function ( $buffer ) use ( $out ) {
				$out->write( $buffer );
				return '';
			},
			1048576
		);
		try {
			export_wp( array( 'content' => 'all' ) );
		} finally {
			ob_end_flush();
			remove_filter( 'query', array( __CLASS__, 'snapshot' ) );
			$replaced  = null === self::$ids;
			self::$ids = null;
			$written   = $out->close();
			// export_wp() said what its response is; the response here is the export screen's.
			if ( ! headers_sent() ) {
				header_remove( 'Content-Description' );
				header_remove( 'Content-Disposition' );
				header_remove( 'Content-Type' );
			}
		}
		if ( ! $replaced ) {
			return new WP_Error( 'wge-wxr', 'この版の WordPress では、エクスポートファイルを分けて作成できませんでした。' );
		}
		if ( ! $written ) {
			return new WP_Error( 'wge-write', 'WordPress のエクスポートファイルを書き込めませんでした。' );
		}
		if ( false === strpos( $out->tail(), '</rss>' ) ) {
			return new WP_Error( 'wge-wxr', 'WordPress のエクスポートファイルが途中で終わっています。' );
		}
		// More items than the file was given means another query took the ids, and the file has
		// everything: refused rather than written so. (Fewer is a post deleted meanwhile.)
		$items = 0;
		$in    = $job->reader( $name );
		while ( false !== $in && false !== ( $line = $in->line() ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$items += substr_count( $line, '<wp:post_id>' );
		}
		if ( false === $in || $in->failed() ) {
			return new WP_Error( 'wge-write', 'WordPress のエクスポートファイルを読み直せませんでした。' );
		}
		$in->close();
		if ( $items > count( $ids ) ) {
			return new WP_Error( 'wge-wxr', 'この版の WordPress では、エクスポートファイルを分けて作成できませんでした。' );
		}
		return true;
	}

	/**
	 * While export_wp() runs: its query for the posts' ids, replaced by the file's ids (once).
	 *
	 * @param string $query A query.
	 * @return string
	 */
	public static function snapshot( $query ) {
		global $wpdb;
		if ( null !== self::$ids && 0 === strpos( $query, "SELECT ID FROM {$wpdb->posts} " ) && false !== strpos( $query, ' WHERE ' ) ) {
			$query     = "SELECT ID FROM {$wpdb->posts} WHERE ID IN (" . self::$ids . ') ORDER BY ID';
			self::$ids = null;
		}
		return $query;
	}

	/**
	 * Where WordPress puts the addresses of its categories and tags, as its permalink settings make them
	 * (the front of the posts' structure, "index.php/", and the bases the permalink screen sets:
	 * docs/design/redirects.md §2.2): for each, the path from the home address before the term's slug
	 * ("/topics/"; a category's parents' slugs come after it), its segments percent-encoded as a list's
	 * path is (WGE_Exporter_Site::archive_path), or null where there is none (plain permalinks: "?cat=12")
	 * or one WGE's check would refuse. A plugin that changes the terms' links with a filter (one that
	 * takes the base away) is not followed.
	 *
	 * @return array{category: string|null, tag: string|null}
	 */
	public static function term_bases() {
		global $wp_rewrite;
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = '' === $home ? '/' : trailingslashit( $home );
		$out  = array();
		foreach ( array( 'category' => 'category', 'tag' => 'post_tag' ) as $key => $taxonomy ) {
			$out[ $key ] = null;
			$struct      = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->get_extra_permastruct( $taxonomy ) : false;
			$tag         = '%' . $taxonomy . '%';
			if ( ! is_string( $struct ) || strlen( $struct ) <= strlen( $tag ) || substr( $struct, -strlen( $tag ) ) !== $tag ) {
				continue;
			}
			$base = substr( $struct, 0, -strlen( $tag ) );
			if ( false !== strpos( $base, '%' ) ) {
				continue;
			}
			$out[ $key ] = WGE_Exporter_Site::archive_path( home_url( '/' . ltrim( $base, '/' ) ), $home );
		}
		return $out;
	}

	/**
	 * Writes the next part of links.json's items (content/links.part, a line of JSON each) from $offset;
	 * at the end, links.json itself. Returns the next offset, or null when done.
	 *
	 * @param WGE_Exporter_Job $job    The job.
	 * @param int              $offset How many items are written.
	 * @return int|null|WP_Error
	 */
	public static function write_links( WGE_Exporter_Job $job, $offset ) {
		global $wpdb;
		$plan = self::read_plan( $job );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$ids  = array_keys( $plan['home'] );
		sort( $ids, SORT_NUMERIC );
		$part = 'content/links.part';
		if ( 0 === $offset ) {
			$job->delete( $part );
		}
		$batch = array_slice( $ids, $offset, self::LINKS_BATCH );
		if ( array() !== $batch ) {
			$in    = implode( ',', array_map( 'intval', $batch ) );
			$rows  = $wpdb->get_results( "SELECT ID, post_type, post_status, guid, post_date, post_name, post_parent FROM {$wpdb->posts} WHERE ID IN ($in) ORDER BY ID" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			$lines = '';
			_prime_post_caches( array_map( 'intval', $batch ), false, false );
			foreach ( $rows as $row ) {
				$link = 'attachment' === $row->post_type ? get_attachment_link( (int) $row->ID ) : get_permalink( (int) $row->ID );
				$link = is_string( $link ) && preg_match( '#^https?://#', $link ) && strlen( $link ) <= 2048 ? $link : '';
				$lines .= wp_json_encode(
					array(
						'id'     => (int) $row->ID,
						'type'   => substr( (string) $row->post_type, 0, 20 ),
						'status' => substr( (string) $row->post_status, 0, 20 ),
						'guid'   => substr( (string) $row->guid, 0, 2048 ),
						'link'   => $link,
						'date'   => substr( (string) $row->post_date, 0, 19 ),
						'name'   => substr( (string) $row->post_name, 0, 400 ),
						'parent' => (int) $row->post_parent,
						'file'   => (int) $plan['home'][ $row->ID ],
					),
					JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				) . "\n";
			}
			$add = $job->open( $part, 'ab' );
			if ( false === $add ) {
				return new WP_Error( 'wge-write', '記事とページのアドレスの一覧を書き込めませんでした。' );
			}
			$add->write( $lines );
			if ( ! $add->close() ) {
				return new WP_Error( 'wge-write', '記事とページのアドレスの一覧を書き込めませんでした。' );
			}
		}
		$next = $offset + count( $batch );
		if ( $next < count( $ids ) ) {
			return $next;
		}
		// links.json, written a line at a time from the part.
		$in  = $job->reader( $part );
		$out = $job->open( 'content/links.json', 'wb' );
		if ( false === $out ) {
			return new WP_Error( 'wge-write', '記事とページのアドレスの一覧を書き込めませんでした。' );
		}
		$out->write( '{"version":1,"base":' . wp_json_encode( home_url(), JSON_UNESCAPED_SLASHES ) . ',"terms":' . wp_json_encode( self::term_bases(), JSON_UNESCAPED_SLASHES ) . ',"items":[' );
		$first = true;
		while ( false !== $in && false !== ( $line = $in->line() ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$line = rtrim( $line, "\n" );
			if ( '' === $line ) {
				continue;
			}
			$out->write( ( $first ? "\n" : ",\n" ) . $line );
			$first = false;
		}
		$out->write( "\n]}\n" );
		$written = $out->close();
		$broken  = false !== $in && $in->failed();
		if ( false !== $in ) {
			$in->close();
		}
		if ( ! $written || $broken ) {
			return new WP_Error( 'wge-write', '記事とページのアドレスの一覧を書き込めませんでした。' );
		}
		$job->delete( $part );
		return null;
	}
}
