<?php
/**
 * The export's manifest and its zip (docs/design/classic-theme-import.md §1.4.2, §1.4.5, §1.4.7):
 * manifest.json, written last, lists every file with its size and SHA-256, the pages measured and why the
 * others were not, the theme and the active plugins. The zip is not kept anywhere: the download writes it
 * as it goes, file after file read from the job's folder (deflated with PHP's zlib when there is one,
 * else stored; each entry's sizes and CRC after its data, in a data descriptor, and all of them again in
 * the central directory, which is what WGE reads). Before anything is sent, check() sees that every file
 * is the job's and that the zip cannot be larger than WGE takes.
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The manifest and the zip.
 */
class WGE_Exporter_Package {

	/** The export's format (wp-export-core.mjs FORMAT). */
	const FORMAT = 1;
	/** The folders of the export, in the order of the manifest. */
	const FOLDERS = array( 'content', 'site', 'pages', 'plugins' );
	/** The pages and widths measured. */
	const PAGES = array( 'front', 'single', 'page', 'list' );
	const WIDTHS = array( 1280, 375 );
	/** The zip's bytes and entries at most (WGE's: wp-export-core.mjs LIMITS). */
	const ZIP_BYTES = 1073741824;
	const ENTRIES   = 1100;

	/**
	 * The export's files (names relative to the job's folder, as the zip names them), in the manifest's
	 * order.
	 *
	 * @param WGE_Exporter_Job $job The job.
	 * @return array
	 */
	public static function files( WGE_Exporter_Job $job ) {
		$out = array();
		foreach ( self::FOLDERS as $folder ) {
			$names = array();
			foreach ( (array) glob( $job->dir . '/' . $folder . '/*.php' ) as $path ) {
				$name = substr( basename( $path ), 0, -4 );
				if ( is_file( $path ) && ! is_link( $path ) && preg_match( '/^[a-z0-9-]+\.(json|xml)$/', $name ) ) {
					$names[] = $folder . '/' . $name;
				}
			}
			sort( $names, SORT_STRING );
			$out = array_merge( $out, $names );
		}
		return $out;
	}

	/**
	 * Writes manifest.json, then checks the job can be zipped (check()).
	 *
	 * @param WGE_Exporter_Job $job The job.
	 * @return true|WP_Error
	 */
	public static function write_manifest( WGE_Exporter_Job $job ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = get_plugins();
		$plugins   = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$file      = (string) $file;
			$slug      = false !== strpos( $file, '/' ) ? dirname( $file ) : preg_replace( '/\.php$/', '', $file );
			$plugins[] = array(
				'slug'    => substr( $slug, 0, 200 ),
				'name'    => substr( isset( $installed[ $file ]['Name'] ) ? (string) $installed[ $file ]['Name'] : $slug, 0, 200 ),
				'version' => substr( isset( $installed[ $file ]['Version'] ) ? (string) $installed[ $file ]['Version'] : '', 0, 50 ),
			);
		}
		$files = array();
		foreach ( self::files( $job ) as $name ) {
			$digest = $job->digest( $name );
			if ( false === $digest ) {
				return self::refused();
			}
			$files[] = array(
				'path'   => $name,
				'size'   => $digest[0],
				'sha256' => $digest[1],
			);
		}
		$measured = array();
		foreach ( self::PAGES as $page ) {
			foreach ( self::WIDTHS as $width ) {
				$key = $page . '-' . $width;
				$m   = isset( $job->state['measured'][ $key ] ) ? $job->state['measured'][ $key ] : array( 'ok' => false, 'reason' => 'skipped' );
				$ok  = ! empty( $m['ok'] ) && $job->has( 'pages/' . $key . '.json' );
				$one = array(
					'page'  => $page,
					'width' => $width,
					'ok'    => $ok,
				);
				if ( ! $ok ) {
					$one['reason'] = isset( $m['reason'] ) && in_array( $m['reason'], array( 'no-page', 'skipped', 'frame-refused', 'timeout', 'too-large', 'error' ), true ) ? $m['reason'] : 'error';
				}
				if ( isset( $job->state['pages'][ $page ]['url'] ) && preg_match( '#^https?://#', (string) $job->state['pages'][ $page ]['url'] ) ) {
					$one['url'] = (string) $job->state['pages'][ $page ]['url'];
				}
				$measured[] = $one;
			}
		}
		$warnings = array();
		foreach ( (array) $job->state['warnings'] as $w ) {
			$warnings[] = array(
				'code'    => (string) $w['code'],
				'message' => substr( (string) $w['message'], 0, 1000 ),
			);
		}
		$theme    = WGE_Exporter_Site::theme();
		$manifest = array(
			'format'    => self::FORMAT,
			'exporter'  => WGE_EXPORTER_VERSION,
			'created'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'wordpress' => substr( (string) get_bloginfo( 'version' ), 0, 50 ),
			'php'       => substr( PHP_VERSION, 0, 50 ),
			'site'      => array(
				'url'      => home_url(),
				'language' => substr( (string) get_bloginfo( 'language' ), 0, 35 ),
				'timezone' => substr( function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : (string) get_option( 'timezone_string' ), 0, 100 ),
			),
			'theme'     => $theme,
			'plugins'   => $plugins,
			'files'     => $files,
			'measured'  => $measured,
			'warnings'  => $warnings,
		);
		if ( ! $job->write( 'manifest.json', WGE_Exporter::json( $manifest, JSON_PRETTY_PRINT ) ) ) {
			return self::refused();
		}
		return self::check( $job );
	}

	/**
	 * Whether the job can be zipped, before anything of the zip is sent: every file one the job wrote and
	 * the manifest lists (and the other way round), and the zip, at its largest (stored, or deflate's
	 * worst), not over what WGE takes (1 GiB, 1,100 entries; wp-export-core.mjs LIMITS). So the zip has no
	 * need of ZIP64, and is never cut short for something that could be known before.
	 *
	 * @param WGE_Exporter_Job $job   The job.
	 * @param int              $limit The zip's bytes at most (WGE's; lower only in the tests).
	 * @return true|WP_Error
	 */
	public static function check( WGE_Exporter_Job $job, $limit = self::ZIP_BYTES ) {
		$names = array_merge( array( 'manifest.json' ), self::files( $job ) );
		if ( count( $names ) > self::ENTRIES ) {
			return self::refused( 'ファイルが多すぎます。' );
		}
		$text     = $job->read( 'manifest.json' );
		$manifest = is_string( $text ) ? json_decode( $text, true ) : null;
		if ( ! is_array( $manifest ) || ! isset( $manifest['files'] ) || ! is_array( $manifest['files'] ) ) {
			return self::refused();
		}
		$sizes = array( 'manifest.json' => strlen( $text ) );
		foreach ( $manifest['files'] as $file ) {
			if ( ! is_array( $file ) || ! isset( $file['path'], $file['size'] ) || ! is_int( $file['size'] ) || $file['size'] < 0 ) {
				return self::refused();
			}
			$sizes[ (string) $file['path'] ] = $file['size'];
		}
		if ( count( $sizes ) !== count( $names ) ) {
			return self::refused();
		}
		$bytes = 22;
		foreach ( $names as $name ) {
			$in = isset( $sizes[ $name ] ) ? $job->reader( $name ) : false;
			if ( false === $in ) {
				return self::refused();
			}
			$in->close();
			$size   = $sizes[ $name ];
			$bytes += 30 + 16 + 46 + 2 * strlen( $name ) + $size + intdiv( $size, 16000 ) * 5 + 64;
		}
		if ( $bytes > $limit ) {
			return self::refused( 'zip ファイルが大きくなりすぎます（WebGenEngine が読み込めるのは 1 GB まで）。' );
		}
		return true;
	}

	/**
	 * Why the zip cannot be made.
	 *
	 * @param string $why What is wrong ('' for what the job's files are not).
	 * @return WP_Error
	 */
	private static function refused( $why = '' ) {
		$why = '' === $why ? 'エクスポートの途中のファイルが、書いたときのままではありません。' : $why;
		return new WP_Error( 'wge-zip', 'zip ファイルを作成できませんでした。' . $why . 'もう一度エクスポートしてください。' );
	}

	/**
	 * The zip's name: wge-export-<the site's name in ASCII>-<date>.zip.
	 *
	 * @return string
	 */
	public static function zip_name() {
		$name = strtolower( remove_accents( (string) get_bloginfo( 'name' ) ) );
		$name = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $name ), '-' );
		if ( '' === $name ) {
			$name = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ), '-' );
		}
		$name = substr( '' === $name ? 'site' : $name, 0, 40 );
		$date = function_exists( 'wp_date' ) ? wp_date( 'Ymd' ) : gmdate( 'Ymd' );
		return 'wge-export-' . $name . '-' . $date . '.zip';
	}

	/**
	 * Writes the zip of manifest.json and the files to the response (echo), as it goes: whether it was
	 * written whole. check() comes first (before anything is sent); a file that is not one the job wrote,
	 * or is found changed as it is read, ends the zip there, without its central directory (a zip no one
	 * takes, never a whole zip with a file left out or wrong).
	 *
	 * @param WGE_Exporter_Job $job The job.
	 * @return bool
	 */
	public static function stream( WGE_Exporter_Job $job ) {
		$names   = array_merge( array( 'manifest.json' ), self::files( $job ) );
		$deflate = function_exists( 'deflate_init' );
		$method  = $deflate ? 8 : 0;
		$now     = getdate();
		$time    = ( $now['hours'] << 11 ) | ( $now['minutes'] << 5 ) | intdiv( $now['seconds'], 2 );
		$date    = ( ( $now['year'] - 1980 ) << 9 ) | ( $now['mon'] << 5 ) | $now['mday'];
		// Bit 3: the sizes and CRC follow the data; bit 11: the names are UTF-8.
		$flags   = 0x0808;
		$central = '';
		$offset  = 0;
		$count   = 0;
		foreach ( $names as $name ) {
			$in = $job->reader( $name );
			if ( false === $in ) {
				return false;
			}
			$local = pack( 'VvvvvvVVVvv', 0x04034b50, 20, $flags, $method, $time, $date, 0, 0, 0, strlen( $name ), 0 ) . $name;
			echo $local; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the zip's bytes.
			$crc    = hash_init( 'crc32b' );
			$ctx    = $deflate ? deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 6 ) ) : null;
			$size   = 0;
			$packed = 0;
			while ( true ) {
				$chunk = $in->read( 262144 );
				if ( false === $chunk ) {
					$in->close();
					return false;
				}
				if ( '' === $chunk ) {
					break;
				}
				hash_update( $crc, $chunk );
				$size  += strlen( $chunk );
				$out    = $deflate ? deflate_add( $ctx, $chunk, ZLIB_NO_FLUSH ) : $chunk;
				$packed += strlen( $out );
				echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the zip's bytes.
			}
			$in->close();
			if ( $deflate ) {
				$out     = deflate_add( $ctx, '', ZLIB_FINISH );
				$packed += strlen( $out );
				echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the zip's bytes.
			}
			$crc32 = (int) hexdec( hash_final( $crc ) );
			echo pack( 'VVVV', 0x08074b50, $crc32, $packed, $size ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the zip's bytes.
			$central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, $flags, $method, $time, $date, $crc32, $packed, $size, strlen( $name ), 0, 0, 0, 0, 0, $offset ) . $name;
			$offset  += strlen( $local ) + $packed + 16;
			++$count;
			flush();
		}
		echo $central; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the zip's bytes.
		echo pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen( $central ), $offset, 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the zip's bytes.
		return true;
	}
}
