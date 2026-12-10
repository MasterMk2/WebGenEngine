<?php
/**
 * Settings of the WordPress the migration plugin is tested in (run-wp.sh), never shipped: small WXR
 * files so that a small site is split, and pages measured without the section marks when asked
 * (?wge_nomarks=1, to see that the marks change nothing).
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

add_filter(
	'wge_exporter_marks',
	static function ( $marks ) {
		return isset( $_GET['wge_nomarks'] ) ? false : $marks; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
);
