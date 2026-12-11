<?php
/**
 * The router of PHP's built-in server for the WordPress of the lowest versions (run-wp.sh min: WordPress
 * 6.0 on PHP 7.4, which has no Apache): a file or folder that is there is served as it is, anything else
 * goes to WordPress's index.php (its pretty permalinks).
 *
 * @package WGE_Exporter
 */

$wge_path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ); // phpcs:ignore
if ( '/' !== $wge_path && file_exists( $_SERVER['DOCUMENT_ROOT'] . $wge_path ) ) {
	return false;
}
$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . '/index.php';
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
