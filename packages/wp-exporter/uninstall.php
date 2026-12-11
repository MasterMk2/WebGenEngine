<?php
/**
 * When the plugin is deleted: every export's temporary files and the plugin's option are removed, and
 * no clean-up stays scheduled (docs/design/classic-theme-import.md §1.4.5).
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-wge-exporter-job.php';

wp_clear_scheduled_hook( WGE_Exporter_Job::CLEANUP );
WGE_Exporter_Job::cleanup( true );
delete_option( WGE_Exporter_Job::OPTION );
