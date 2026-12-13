<?php
/**
 * Validate one plugin release contract or all releaseable plugin directories.
 *
 * Usage:
 *   php scripts/validate-plugin-release.php
 *   php scripts/validate-plugin-release.php themisdb-db-backup
 */

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This validator must run from CLI.\n" );
	exit( 2 );
}

$root = dirname( __DIR__ );
$requested_slug = $argv[1] ?? '';
$plugin_directories = array();
if ( $requested_slug ) {
	$plugin_directories[] = $root . DIRECTORY_SEPARATOR . $requested_slug;
} else {
	$tracked = array();
	@exec( 'git -C ' . escapeshellarg( $root ) . ' ls-files', $tracked );
	$slugs = array();
	foreach ( $tracked as $file ) {
		$slug = strtok( $file, '/\\' );
		if ( $slug && false === strpos( $slug, '.' ) && is_dir( $root . DIRECTORY_SEPARATOR . $slug ) ) {
			$slugs[ $slug ] = true;
		}
	}
	foreach ( array_keys( $slugs ) as $slug ) {
		$plugin_directories[] = $root . DIRECTORY_SEPARATOR . $slug;
	}
}

$failures = 0;
$validated = 0;

foreach ( $plugin_directories as $directory ) {
	$slug = basename( $directory );
	$metadata_file = $directory . DIRECTORY_SEPARATOR . 'update-info.json';
	$main_file = '';
	$header_version = '';
	$header_text = '';

	$php_files = (array) glob( $directory . '/*.php' );
	$matching_files = array();
	foreach ( $php_files as $php_file ) {
		$content = (string) file_get_contents( $php_file );
		if ( preg_match( '/^\s*\*\s*Plugin Name\s*:/m', $content ) ) {
			$matching_files[] = $php_file;
		}
	}

	if ( count( $matching_files ) === 1 ) {
		$main_file = $matching_files[0];
		$header_text = (string) file_get_contents( $main_file );
		if ( preg_match( '/^\s*\*\s*Version\s*:\s*([^\r\n]+)/m', $header_text, $matches ) ) {
			$header_version = trim( $matches[1] );
		}
	}

	$is_plugin = ! empty( $matching_files );
	if ( $requested_slug && ! $is_plugin ) {
		fwrite( STDERR, "FAIL {$slug}: no unique plugin header found\n" );
		++$failures;
		continue;
	}
	if ( ! $is_plugin ) {
		continue;
	}
	if ( ! is_file( $metadata_file ) ) {
		fwrite( STDERR, "FAIL {$slug}: missing update-info.json\n" );
		++$failures;
		continue;
	}

	$metadata = json_decode( (string) file_get_contents( $metadata_file ), true );
	$metadata_version = is_array( $metadata ) ? trim( (string) ( $metadata['version'] ?? '' ) ) : '';
	$lifecycle = is_array( $metadata )
		? strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) ( $metadata['lifecycle'] ?? '' ) ) )
		: '';
	$replacement = is_array( $metadata ) ? trim( (string) ( $metadata['replacement'] ?? '' ) ) : '';
	if ( count( $matching_files ) !== 1 || '' === $header_version ) {
		fwrite( STDERR, "FAIL {$slug}: expected one plugin main file and one header version\n" );
		++$failures;
		continue;
	}
	if ( '' === $metadata_version || $metadata_version !== $header_version ) {
		fwrite( STDERR, "FAIL {$slug}: header {$header_version} != update-info {$metadata_version}\n" );
		++$failures;
		continue;
	}
	if ( ! in_array( $lifecycle, array( 'active', 'compatibility', 'deprecated', 'example' ), true ) ) {
		fwrite( STDERR, "FAIL {$slug}: invalid lifecycle {$lifecycle}\n" );
		++$failures;
		continue;
	}
	if ( 'active' !== $lifecycle && '' === $replacement ) {
		fwrite( STDERR, "FAIL {$slug}: lifecycle {$lifecycle} requires replacement\n" );
		++$failures;
		continue;
	}

	$updater_pattern = '/new\s+ThemisDB_Plugin_Updater\s*\(/';
	$slug_pattern = '/new\s+ThemisDB_Plugin_Updater\s*\((.*?)\);/s';
	if ( ! preg_match( $updater_pattern, $header_text ) ) {
		fwrite( STDERR, "FAIL {$slug}: plugin does not initialize ThemisDB_Plugin_Updater\n" );
		++$failures;
		continue;
	}
	preg_match( $slug_pattern, $header_text, $updater_match );
	$updater_call = $updater_match[1] ?? '';
	if ( ! preg_match( '/[\'"]' . preg_quote( $slug, '/' ) . '[\'"]/', $updater_call ) ) {
		fwrite( STDERR, "FAIL {$slug}: updater slug does not match directory name\n" );
		++$failures;
		continue;
	}

	++$validated;
	echo "PASS {$slug}: {$metadata_version} [{$lifecycle}] (" . basename( $main_file ) . ")\n";
}

if ( 0 === $validated && ! $failures ) {
	fwrite( STDERR, "No plugin directories found.\n" );
	exit( 1 );
}

echo "{$validated} plugin release contracts validated; {$failures} failures.\n";
exit( $failures ? 1 : 0 );
