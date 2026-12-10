<?php
/**
 * The export's manifest and its zip (docs/design/classic-theme-import.md §1.4.2, §1.4.5): manifest.json,
 * written last, lists every file with its size and SHA-256, the pages measured and why the others were
 * not, the theme and the active plugins; then every file goes in one zip. ZipArchive when PHP has it,
 * else PclZip, which WordPress carries (the plugin carries no zip library of its own).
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

	/**
	 * The export's files (names relative to the job's folder), in the manifest's order.
	 *
	 * @param WGE_Exporter_Job $job The job.
	 * @return array
	 */
	public static function files( WGE_Exporter_Job $job ) {
		$out = array();
		foreach ( self::FOLDERS as $folder ) {
			$names = array();
			foreach ( (array) glob( $job->path( $folder ) . '/*' ) as $path ) {
				$name = basename( $path );
				if ( is_file( $path ) && ! is_link( $path ) && preg_match( '/\.(json|xml)$/', $name ) ) {
					$names[] = $folder . '/' . $name;
				}
			}
			sort( $names, SORT_STRING );
			$out = array_merge( $out, $names );
		}
		return $out;
	}

	/**
	 * Writes manifest.json.
	 *
	 * @param WGE_Exporter_Job $job The job.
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
			$path    = $job->path( $name );
			$files[] = array(
				'path'   => $name,
				'size'   => (int) filesize( $path ),
				'sha256' => hash_file( 'sha256', $path ),
			);
		}
		$measured = array();
		foreach ( self::PAGES as $page ) {
			foreach ( self::WIDTHS as $width ) {
				$key = $page . '-' . $width;
				$m   = isset( $job->state['measured'][ $key ] ) ? $job->state['measured'][ $key ] : array( 'ok' => false, 'reason' => 'skipped' );
				$ok  = ! empty( $m['ok'] ) && file_exists( $job->path( 'pages/' . $key . '.json' ) );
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
		$theme = WGE_Exporter_Site::theme();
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
		$job->write( 'manifest.json', WGE_Exporter::json( $manifest, JSON_PRETTY_PRINT ) );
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
	 * Writes the zip (export.zip in the job's folder) of manifest.json and the files.
	 *
	 * @param WGE_Exporter_Job $job The job.
	 * @return true|WP_Error
	 */
	public static function write_zip( WGE_Exporter_Job $job ) {
		$zip_path = $job->path( 'export.zip' );
		if ( file_exists( $zip_path ) ) {
			unlink( $zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		$names = array_merge( array( 'manifest.json' ), self::files( $job ) );
		/**
		 * Whether to write the zip with ZipArchive (else WordPress's PclZip).
		 *
		 * @param bool $use Whether PHP has ZipArchive.
		 */
		if ( apply_filters( 'wge_exporter_use_ziparchive', class_exists( 'ZipArchive' ) ) ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				return new WP_Error( 'wge-zip', 'zip ファイルを作成できませんでした。' );
			}
			foreach ( $names as $name ) {
				$zip->addFile( $job->path( $name ), $name );
			}
			if ( ! $zip->close() ) {
				return new WP_Error( 'wge-zip', 'zip ファイルを作成できませんでした。' );
			}
		} else {
			require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
			$zip   = new PclZip( $zip_path );
			$paths = array();
			foreach ( $names as $name ) {
				$paths[] = $job->path( $name );
			}
			$done = $zip->create( $paths, PCLZIP_OPT_REMOVE_PATH, $job->dir );
			if ( 0 === $done ) {
				return new WP_Error( 'wge-zip', 'zip ファイルを作成できませんでした。（詳細: ' . $zip->errorInfo( true ) . '）' );
			}
		}
		return true;
	}
}
