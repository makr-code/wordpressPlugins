<?php
/**
 * Validate a WordPress theme release contract.
 *
 * Usage:
 *   php scripts/validate-theme-release.php themisdb-pulse 3.6.2 [wordpress-themes/themisdb-pulse]
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php scripts/validate-theme-release.php <theme-slug> [expected-version]\n" );
	exit( 2 );
}

$root             = dirname( __DIR__ );
$theme_slug       = trim( (string) $argv[1] );
$expected_version = isset( $argv[2] ) ? trim( (string) $argv[2] ) : '';
$theme_relative   = isset( $argv[3] ) ? trim( (string) $argv[3] ) : $theme_slug;
$failures         = array();
if (
	'' === $theme_relative
	|| '/' === substr( $theme_relative, 0, 1 )
	|| '\\' === substr( $theme_relative, 0, 1 )
	|| false !== strpos( $theme_relative, '..' )
) {
	$failures[] = "invalid theme directory: {$theme_relative}";
	$theme_relative = $theme_slug;
}
$theme_dir        = $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $theme_relative );
$style_path       = $theme_dir . DIRECTORY_SEPARATOR . 'style.css';
$metadata_path    = $theme_dir . DIRECTORY_SEPARATOR . 'update-info.json';
$functions_path   = $theme_dir . DIRECTORY_SEPARATOR . 'functions.php';

if ( ! is_dir( $theme_dir ) || ! is_file( $style_path ) ) {
	$failures[] = "theme directory or style.css is missing: {$theme_slug}";
}

$headers = array();
if ( is_file( $style_path ) ) {
	$style = (string) file_get_contents( $style_path );
	foreach ( array( 'Theme Name', 'Version', 'Requires at least', 'Tested up to', 'Requires PHP' ) as $header ) {
		$pattern = '/^' . preg_quote( $header, '/' ) . ':\s*(.+)$/mi';
		$headers[ $header ] = preg_match( $pattern, $style, $match ) ? trim( $match[1] ) : '';
	}
}

if ( is_file( $metadata_path ) ) {
	$metadata = json_decode( (string) file_get_contents( $metadata_path ), true );
} else {
	$metadata = null;
	$failures[] = "missing update-info.json: {$metadata_path}";
}

$pairs = array(
	'name' => 'Theme Name',
	'version' => 'Version',
	'requires' => 'Requires at least',
	'tested' => 'Tested up to',
	'requires_php' => 'Requires PHP',
);
foreach ( $pairs as $metadata_key => $header_key ) {
	$metadata_value = is_array( $metadata ) ? trim( (string) ( $metadata[ $metadata_key ] ?? '' ) ) : '';
	$header_value   = trim( (string) ( $headers[ $header_key ] ?? '' ) );
	if ( '' === $metadata_value || '' === $header_value ) {
		$failures[] = "{$metadata_key}/{$header_key} is missing";
	} elseif ( $metadata_value !== $header_value ) {
		$failures[] = "{$metadata_key} ({$metadata_value}) != {$header_key} ({$header_value})";
	}
}

$style_version = (string) ( $headers['Version'] ?? '' );
if ( '' !== $expected_version && $style_version !== $expected_version ) {
	$failures[] = "style.css version {$style_version} != expected {$expected_version}";
}

if ( is_file( $functions_path ) ) {
	$functions = (string) file_get_contents( $functions_path );
	if ( false !== strpos( $functions, 'ThemisDB_Theme_Updater' ) ) {
		$pattern = '/new\s+ThemisDB_Theme_Updater\s*\(\s*[\'"]' . preg_quote( $theme_slug, '/' ) . '[\'"]/';
		if ( ! preg_match( $pattern, $functions ) ) {
			$failures[] = "theme updater slug does not match {$theme_slug}";
		}
	}
	$normalized_constant = strtoupper( str_replace( '-', '_', $theme_slug ) ) . '_VERSION';
	$constant_pattern = '/define\s*\(\s*[\'"]' . preg_quote( $normalized_constant, '/' ) . '[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/';
	if ( preg_match( $constant_pattern, $functions, $constant_match ) && trim( $constant_match[1] ) !== $style_version ) {
		$failures[] = "{$normalized_constant} (" . trim( $constant_match[1] ) . ") != style.css version {$style_version}";
	}
}

if ( $failures ) {
	foreach ( $failures as $failure ) {
		fwrite( STDERR, "FAIL {$theme_slug}: {$failure}\n" );
	}
	exit( 1 );
}

echo "PASS {$theme_slug}: {$style_version}\n";
