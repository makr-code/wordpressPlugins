<?php
/**
 * Publish a Site Sync delta from VS Code or WP-CLI-style automation.
 *
 * Usage:
 *   php tools/publish-delta.php /path/to/wp-load.php
 *   php tools/publish-delta.php /path/to/wp-load.php 123
 *   WP_LOAD_PATH=/path/to/wp-load.php php tools/publish-delta.php --post=123
 */

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "Site Sync CLI must run from the command line.\n" );
	exit( 2 );
}

$wp_load = getenv( 'WP_LOAD_PATH' ) ?: ( $argv[1] ?? '' );
if ( '' === $wp_load || ! is_readable( $wp_load ) ) {
	fwrite( STDERR, "Usage: php tools/publish-delta.php /path/to/wp-load.php [post-id-or-slug]\n" );
	exit( 2 );
}
require $wp_load;

if ( ! class_exists( 'TDSS_Exporter' ) ) {
	fwrite( STDERR, "ThemisDB Site Sync is not loaded.\n" );
	exit( 2 );
}

$post_reference = $argv[2] ?? '';
if ( 0 === strpos( $post_reference, '--post=' ) ) {
	$post_reference = substr( $post_reference, strlen( '--post=' ) );
}

if ( '' === $post_reference ) {
	$result = TDSS_Exporter::publish_delta();
} else {
	$post_id = ctype_digit( (string) $post_reference ) ? (int) $post_reference : 0;
	if ( ! $post_id ) {
		$post = get_page_by_path( sanitize_title( $post_reference ), OBJECT, TDSS_State::allowed_post_types() );
		$post_id = $post ? (int) $post->ID : 0;
	}
	if ( ! $post_id ) {
		fwrite( STDERR, "Post not found: {$post_reference}\n" );
		exit( 2 );
	}
	$result = TDSS_Exporter::publish_post_delta( $post_id );
}

if ( is_wp_error( $result ) ) {
	fwrite( STDERR, $result->get_error_code() . ': ' . $result->get_error_message() . "\n" );
	exit( 1 );
}
echo wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
