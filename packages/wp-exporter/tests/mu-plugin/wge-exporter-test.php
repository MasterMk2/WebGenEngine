<?php
/**
 * Settings of the WordPress the migration plugin is tested in (run-wp.sh), never shipped: small WXR
 * files so that a small site is split, pages measured without the section marks when asked
 * (?wge_nomarks=1, to see that the marks change nothing), and the signed-in user's own nonces.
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

// The signed-in user's own nonces of the export screen and of a measured page, so that the tests can
// send a user who may not export with a nonce that is right for them (and see the capability refuse).
add_action(
	'wp_ajax_wge_test_nonces',
	static function () {
		wp_send_json(
			array(
				'exporter' => wp_create_nonce( 'wge_exporter' ),
				'measure'  => wp_create_nonce( 'wge_measure' ),
			)
		);
	}
);

add_filter(
	'wge_exporter_marks',
	static function ( $marks ) {
		return isset( $_GET['wge_nomarks'] ) ? false : $marks; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
);
