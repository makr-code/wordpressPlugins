<?php
/**
 * Plugin Name: ThemisDB Site Sync
 * Plugin URI: https://github.com/makr-code/wordpressPlugins
 * Update URI: https://github.com/makr-code/wordpressPlugins
 * Description: Delta-first, signed WordPress content releases with GitHub-backed distribution.
 * Version: 1.0.11
 * Author: makr-code
 * Author URI: https://github.com/makr-code/wordpressPlugins
 * License: MIT
 * Text Domain: themisdb-site-sync
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TDSS_VERSION', '1.0.11' );
define( 'TDSS_FILE', __FILE__ );
define( 'TDSS_DIR', plugin_dir_path( __FILE__ ) );
define( 'TDSS_URL', plugin_dir_url( __FILE__ ) );

if ( ! class_exists( 'ThemisDB_Plugin_Updater' ) ) {
	$themisdb_updater_shared = dirname( TDSS_DIR ) . '/includes/class-themisdb-plugin-updater.php';
	$themisdb_updater_local  = TDSS_DIR . 'includes/class-themisdb-plugin-updater.php';

	if ( file_exists( $themisdb_updater_shared ) ) {
		require_once $themisdb_updater_shared;
	} elseif ( file_exists( $themisdb_updater_local ) ) {
		require_once $themisdb_updater_local;
	}
}

if ( class_exists( 'ThemisDB_Plugin_Updater' ) ) {
	new ThemisDB_Plugin_Updater( TDSS_FILE, 'themisdb-site-sync', TDSS_VERSION );
}

require_once TDSS_DIR . 'includes/class-tdss-state.php';
require_once TDSS_DIR . 'includes/class-tdss-package.php';
require_once TDSS_DIR . 'includes/class-tdss-github.php';
require_once TDSS_DIR . 'includes/class-tdss-exporter.php';
require_once TDSS_DIR . 'includes/class-tdss-receiver.php';
require_once TDSS_DIR . 'includes/class-tdss-admin.php';

function tdss_activate_plugin() {
	TDSS_State::activate();
	TDSS_State::ensure_site_uuid();
}
register_activation_hook( TDSS_FILE, 'tdss_activate_plugin' );

function tdss_init_plugin() {
	TDSS_State::init();
	TDSS_Receiver::init();

	if ( is_admin() ) {
		new TDSS_Admin();
	}
}
add_action( 'plugins_loaded', 'tdss_init_plugin' );

function tdss_uninstall_plugin() {
	TDSS_State::uninstall();
}
register_uninstall_hook( TDSS_FILE, 'tdss_uninstall_plugin' );
