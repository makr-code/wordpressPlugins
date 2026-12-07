<?php
/**
 * Plugin Name: ThemisDB Email Briefings
 * Plugin URI: https://github.com/makr-code/wordpressPlugins
 * Update URI: https://github.com/makr-code/wordpressPlugins
 * Description: Double-opt-in newsletters and security advisories with auditable, token-based subscription management.
 * Version: 1.0.0
 * Author: makr-code
 * Author URI: https://github.com/makr-code/wordpressPlugins
 * License: MIT
 * Text Domain: themisdb-email-briefings
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TDEB_VERSION', '1.0.0' );
define( 'TDEB_FILE', __FILE__ );
define( 'TDEB_DIR', plugin_dir_path( __FILE__ ) );
define( 'TDEB_URL', plugin_dir_url( __FILE__ ) );

if ( ! class_exists( 'ThemisDB_Plugin_Updater' ) ) {
	$themisdb_updater_shared = dirname( TDEB_DIR ) . '/includes/class-themisdb-plugin-updater.php';
	$themisdb_updater_local  = TDEB_DIR . 'includes/class-themisdb-plugin-updater.php';

	if ( file_exists( $themisdb_updater_shared ) ) {
		require_once $themisdb_updater_shared;
	} elseif ( file_exists( $themisdb_updater_local ) ) {
		require_once $themisdb_updater_local;
	}
}

if ( class_exists( 'ThemisDB_Plugin_Updater' ) ) {
	new ThemisDB_Plugin_Updater( TDEB_FILE, 'themisdb-email-briefings', TDEB_VERSION );
}

require_once TDEB_DIR . 'includes/class-tdeb-database.php';
require_once TDEB_DIR . 'includes/class-tdeb-subscribers.php';
require_once TDEB_DIR . 'includes/class-tdeb-mailer.php';
require_once TDEB_DIR . 'includes/class-tdeb-frontend.php';
require_once TDEB_DIR . 'includes/class-tdeb-admin.php';

register_activation_hook( TDEB_FILE, array( 'TDEB_Database', 'activate' ) );

add_action(
	'plugins_loaded',
	static function () {
		TDEB_Frontend::init();
		TDEB_Admin::init();
		TDEB_Mailer::init();
	}
);

register_deactivation_hook(
	TDEB_FILE,
	static function () {
		wp_clear_scheduled_hook( TDEB_Mailer::CRON_HOOK );
	}
);
