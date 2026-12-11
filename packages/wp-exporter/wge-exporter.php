<?php
/**
 * Plugin Name:       WebGenEngine Exporter
 * Plugin URI:        https://github.com/MasterMk2/WebGenEngine
 * Description:       サイトの本文・テーマの見た目・主要プラグインのデータを、WebGenEngine にインポートできる zip ファイルにまとめてエクスポートします（ツール → WebGenEngine へエクスポート）。
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            WebGenEngine
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       wge-exporter
 *
 * The migration plugin of WebGenEngine (docs/design/classic-theme-import.md §1.4). It runs inside the
 * WordPress being moved from, writes one zip for WebGenEngine's "WordPress からインポート" and sends
 * nothing anywhere. Written for PHP 7.4 and WordPress 6.0 and later; it shares no code with
 * WebGenEngine itself (PHP 8.3), except classic-measure.js, a copy of WebGenEngine's measuring.
 *
 * @package WGE_Exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WGE_EXPORTER_VERSION', '0.1.0' );
define( 'WGE_EXPORTER_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-wge-exporter-job.php';
require_once __DIR__ . '/includes/class-wge-exporter-measure.php';
require_once __DIR__ . '/includes/class-wge-exporter-content.php';
require_once __DIR__ . '/includes/class-wge-exporter-site.php';
require_once __DIR__ . '/includes/class-wge-exporter-plugins.php';
require_once __DIR__ . '/includes/class-wge-exporter-package.php';
require_once __DIR__ . '/includes/class-wge-exporter.php';

register_activation_hook( __FILE__, array( 'WGE_Exporter_Job', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WGE_Exporter_Job', 'deactivate' ) );
WGE_Exporter::init();
