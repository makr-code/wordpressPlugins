<?php

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_readable( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php foundation-test.php /path/to/wp-load.php\n" );
	exit( 1 );
}

require $argv[1];

$checks = 0;
$check  = static function ( $condition, $message ) use ( &$checks ) {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
	++$checks;
	echo 'PASS: ' . $message . PHP_EOL;
};

$check( class_exists( 'TDBF_Jobs' ), 'Build fulfillment plugin is loaded' );
$check( false !== has_action( 'themisdb_license_activated', array( 'TDBF_Jobs', 'enqueue_for_license' ) ), 'Active licenses enqueue fulfillment jobs' );
$check( defined( 'THEMISDB_DB_BACKUP_VERSION' ) || defined( 'THEMISDB_GITHUB_BRIDGE_VERSION' ), 'Shared WordPress environment includes the required infrastructure' );

global $wpdb;
$order_number = 'TDBF-' . wp_generate_uuid4();
$wpdb->insert(
	$wpdb->prefix . 'themisdb_orders',
	array(
		'order_number'                  => $order_number,
		'customer_id'                   => 1,
		'customer_email'                => 'build-audit@example.invalid',
		'customer_name'                 => 'Build Audit',
		'customer_type'                 => 'business',
		'product_type'                  => 'database',
		'product_edition'               => 'enterprise',
		'legal_terms_accepted'          => 1,
		'legal_privacy_accepted'        => 1,
		'legal_withdrawal_acknowledged' => 1,
		'status'                        => 'confirmed',
	)
);
$order_id    = (int) $wpdb->insert_id;
$license_key = 'THEMIS-TEST-' . wp_generate_password( 8, false, false );
$wpdb->insert(
	$wpdb->prefix . 'themisdb_licenses',
	array(
		'license_key'     => $license_key,
		'order_id'        => $order_id,
		'contract_id'     => 0,
		'customer_id'     => 1,
		'product_edition' => 'enterprise',
		'license_type'    => 'standard',
		'license_status'  => 'pending',
	)
);
$license_id = (int) $wpdb->insert_id;

$check( ThemisDB_License_Manager::activate_license( $license_id ), 'License activation succeeds' );
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
$job = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT * FROM ' . TDBF_Database::table_jobs() . ' WHERE license_id = %d',
		$license_id
	)
);
// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
$check( $job && 'pending_dispatch' === $job->status, 'License activation creates one pending build job' );
$request = json_decode( $job->build_request_json, true );
$check(
	is_array( $request )
	&& empty( $request['license_file'] )
	&& empty( $request['license_key'] )
	&& empty( $request['customer_email'] ),
	'Build request excludes raw license keys and customer PII'
);
$second_id = TDBF_Jobs::enqueue_for_license( $license_id );
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
$count = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM ' . TDBF_Database::table_jobs() . ' WHERE license_id = %d',
		$license_id
	)
);
// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
$check( (int) $second_id === (int) $job->id && 1 === $count, 'Build job creation is idempotent per license' );

$wpdb->delete( TDBF_Database::table_jobs(), array( 'id' => (int) $job->id ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'themisdb_licenses', array( 'id' => $license_id ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'themisdb_orders', array( 'id' => $order_id ), array( '%d' ) );
delete_transient( 'tdbf_dispatch_token_' . (int) $job->id );

echo $checks . ' build fulfillment foundation checks passed.' . PHP_EOL;
