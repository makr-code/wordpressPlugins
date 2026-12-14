<?php

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_readable( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php data-routes-test.php /path/to/wp-load.php\n" );
	exit( 1 );
}

require $argv[1];

$manager = ThemisDB_Taxonomy_Manager_Plugin::get_instance();
$checks = 0;
$check = static function ( $condition, $message ) use ( &$checks ) {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
	++$checks;
	echo 'PASS: ' . $message . PHP_EOL;
};

$private_request = new WP_REST_Request( 'GET' );
$private_request->set_param( 'taxonomy', 'post_tag' );
$check( is_wp_error( $manager->rest_get_taxonomy_terms( $private_request ) ), 'Public taxonomy terms reject non-contract taxonomies' );
$check( is_wp_error( $manager->rest_get_taxonomy_tree( $private_request ) ), 'Public taxonomy tree rejects non-contract taxonomies' );

$public_request = new WP_REST_Request( 'GET' );
$public_request->set_param( 'taxonomy', 'themisdb_feature' );
$check( ! is_wp_error( $manager->rest_get_taxonomy_terms( $public_request ) ), 'Declared ThemisDB taxonomy remains publicly readable' );

echo $checks . ' taxonomy data-route checks passed.' . PHP_EOL;
