<?php
/**
 * Plugin Name: ThemisDB Build Fulfillment
 * Plugin URI: https://github.com/makr-code/wordpressPlugins
 * Update URI: https://github.com/makr-code/wordpressPlugins
 * Description: Fulfill active licensed orders with GitHub-hosted builds and protected WordPress downloads.
 * Version: 1.0.0
 * Author: makr-code
 * Author URI: https://github.com/makr-code/wordpressPlugins
 * License: MIT
 * Text Domain: themisdb-build-fulfillment
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TDBF_VERSION', '1.0.0' );
define( 'TDBF_FILE', __FILE__ );
define( 'TDBF_DIR', plugin_dir_path( __FILE__ ) );
define( 'TDBF_URL', plugin_dir_url( __FILE__ ) );

if ( ! class_exists( 'ThemisDB_Plugin_Updater' ) ) {
	$themisdb_updater_shared = dirname( TDBF_DIR ) . '/includes/class-themisdb-plugin-updater.php';
	$themisdb_updater_local  = TDBF_DIR . 'includes/class-themisdb-plugin-updater.php';

	if ( file_exists( $themisdb_updater_shared ) ) {
		require_once $themisdb_updater_shared;
	} elseif ( file_exists( $themisdb_updater_local ) ) {
		require_once $themisdb_updater_local;
	}
}

if ( class_exists( 'ThemisDB_Plugin_Updater' ) ) {
	new ThemisDB_Plugin_Updater( TDBF_FILE, 'themisdb-build-fulfillment', TDBF_VERSION );
}

require_once TDBF_DIR . 'includes/class-tdbf-database.php';
require_once TDBF_DIR . 'includes/class-tdbf-jobs.php';
require_once TDBF_DIR . 'includes/class-tdbf-dispatcher.php';
require_once TDBF_DIR . 'includes/class-tdbf-ingestor.php';
require_once TDBF_DIR . 'includes/class-tdbf-downloads.php';
require_once TDBF_DIR . 'includes/class-tdbf-admin.php';

function tdbf_activate_plugin( $network_wide = false ) {
	$activate_site = static function () {
		TDBF_Database::activate();
		TDBF_Dispatcher::activate();
	};

	if ( $network_wide && is_multisite() ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			$activate_site();
			restore_current_blog();
		}
		return;
	}

	$activate_site();
}

register_activation_hook( TDBF_FILE, 'tdbf_activate_plugin' );

add_action(
	'plugins_loaded',
	static function () {
		TDBF_Database::maybe_upgrade();
		TDBF_Jobs::init();
		TDBF_Dispatcher::init();
		TDBF_Ingestor::init();
		TDBF_Downloads::init();
		TDBF_Admin::init();
	}
);

register_deactivation_hook(
	TDBF_FILE,
	static function () {
		wp_clear_scheduled_hook( TDBF_Dispatcher::CRON_HOOK );
	}
);
