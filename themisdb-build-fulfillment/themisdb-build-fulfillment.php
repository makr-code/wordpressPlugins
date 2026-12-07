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

require_once TDBF_DIR . 'includes/class-tdbf-database.php';
require_once TDBF_DIR . 'includes/class-tdbf-jobs.php';

register_activation_hook( TDBF_FILE, array( 'TDBF_Database', 'activate' ) );

add_action(
	'plugins_loaded',
	static function () {
		TDBF_Jobs::init();
	}
);
