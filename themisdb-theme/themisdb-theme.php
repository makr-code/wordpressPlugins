<?php
/**
 * Plugin Name: ThemisDB Theme Shortcodes
 * Plugin URI:  https://github.com/makr-code/wordpressPlugins/tree/main/themisdb-theme
 * Description: Stellt ThemisDB-Theme-Shortcodes (Sections, FAQ, Timeline, State-Grid, Kontakt) theme-neutral bereit.
 * Version:     1.0.0
 * Author:      ThemisDB Team
 * License:     MIT
 * Text Domain: themisdb-theme
 * Update URI:  https://github.com/makr-code/wordpressPlugins/tree/main/themisdb-theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Nicht laden wenn themisdb-theme bereits als aktives Theme läuft (functions.php wird dann via Theme-Bootstrap geladen)
if ( get_stylesheet() === 'themisdb-theme' || get_template() === 'themisdb-theme' ) {
	return;
}

// Konstanten mit Plugin-Pfad vorbelegen – functions.php-define() wird dann ignoriert
if ( ! defined( 'THEMISDB_THEME_VERSION' ) ) {
	define( 'THEMISDB_THEME_VERSION', '1.0.0' );
}
if ( ! defined( 'THEMISDB_THEME_DIR' ) ) {
	define( 'THEMISDB_THEME_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'THEMISDB_THEME_URI' ) ) {
	define( 'THEMISDB_THEME_URI', plugin_dir_url( __FILE__ ) );
}

if (!class_exists('ThemisDB_Plugin_Updater')) {
	$themisdb_updater_local = THEMISDB_THEME_DIR . 'includes/class-themisdb-plugin-updater.php';
	$themisdb_updater_shared = dirname(THEMISDB_THEME_DIR) . '/includes/class-themisdb-plugin-updater.php';
	if (file_exists($themisdb_updater_local)) {
		require_once $themisdb_updater_local;
	} elseif (file_exists($themisdb_updater_shared)) {
		require_once $themisdb_updater_shared;
	}
}

if (class_exists('ThemisDB_Plugin_Updater') && !defined('THEMISDB_THEME_PLUGIN_UPDATER_REGISTERED')) {
	new ThemisDB_Plugin_Updater(
		__FILE__,
		'themisdb-theme',
		THEMISDB_THEME_VERSION
	);
	define('THEMISDB_THEME_PLUGIN_UPDATER_REGISTERED', true);
}

require_once plugin_dir_path( __FILE__ ) . 'functions.php';
