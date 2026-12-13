<?php

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_readable( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php foundation-test.php /path/to/wp-load.php\n" );
	exit( 1 );
}

if ( ! defined( 'THEMISDB_BUILD_CALLBACK_SECRET' ) ) {
	define( 'THEMISDB_BUILD_CALLBACK_SECRET', 'test-build-callback-secret' );
}
if ( ! defined( 'THEMISDB_BUILD_STORAGE_DIR' ) ) {
	define( 'THEMISDB_BUILD_STORAGE_DIR', sys_get_temp_dir() . '/tdbf-test-' . bin2hex( random_bytes( 6 ) ) );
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
$license_id           = (int) $wpdb->insert_id;
$original_customer_id = get_user_meta( 1, 'themisdb_customer_id', true );
update_user_meta( 1, 'themisdb_customer_id', 1 );
register_shutdown_function(
	static function () use ( $order_id, $license_id, $original_customer_id ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$jobs = $wpdb->get_results( $wpdb->prepare( 'SELECT id,artifact_path FROM ' . TDBF_Database::table_jobs() . ' WHERE license_id = %d', $license_id ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $jobs as $audit_job ) {
			$path = (string) $audit_job->artifact_path;
			if ( '' !== $path && is_file( $path ) ) {
				wp_delete_file( $path );
				@rmdir( dirname( $path ) );
			}
			$wpdb->delete( TDBF_Database::table_jobs(), array( 'id' => (int) $audit_job->id ), array( '%d' ) );
			delete_transient( 'tdbf_dispatch_token_' . (int) $audit_job->id );
		}
		$wpdb->delete( $wpdb->prefix . 'themisdb_licenses', array( 'id' => $license_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'themisdb_orders', array( 'id' => $order_id ), array( '%d' ) );
		if ( '' === $original_customer_id ) {
			delete_user_meta( 1, 'themisdb_customer_id' );
		} else {
			update_user_meta( 1, 'themisdb_customer_id', $original_customer_id );
		}
	}
);

$mismatched = TDBF_Jobs::enqueue_for_license(
	999999,
	array(
		'license_status'  => 'active',
		'order_id'        => $order_id,
		'customer_id'     => 2,
		'product_edition' => 'enterprise',
		'max_nodes'       => 100,
		'max_cores'       => -1,
		'max_storage_gb'  => -1,
	)
);
$check( is_wp_error( $mismatched ), 'Order and license customer identities must match before job creation' );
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

$captured_dispatch = null;
$dispatch_filter   = static function ( $preempt, $args, $url ) use ( &$captured_dispatch ) {
	if ( 'GET' === ( $args['method'] ?? '' ) ) {
		return array(
			'headers'  => array(),
			'body'     => '{"private":true}',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}
	$captured_dispatch = array(
		'url'  => $url,
		'args' => $args,
	);
	return array(
		'headers'  => array(),
		'body'     => '',
		'response' => array(
			'code'    => 204,
			'message' => 'No Content',
		),
		'cookies'  => array(),
	);
};
$original_options  = array(
	'tdbf_github_repository'       => get_option( 'tdbf_github_repository', null ),
	'tdbf_github_workflow'         => get_option( 'tdbf_github_workflow', null ),
	'tdbf_github_ref'              => get_option( 'tdbf_github_ref', null ),
	'themisdb_github_bridge_token' => get_option( 'themisdb_github_bridge_token', null ),
);
update_option( 'tdbf_github_repository', 'makr-code/themisdb-builds' );
update_option( 'tdbf_github_workflow', 'licensed-build.yml' );
update_option( 'tdbf_github_ref', 'main' );
update_option( 'themisdb_github_bridge_token', 'test-bridge-token' );
add_filter( 'pre_http_request', $dispatch_filter, 10, 3 );
$check( true === TDBF_Dispatcher::dispatch_job_id( (int) $job->id ), 'Pending build is dispatched once' );
remove_filter( 'pre_http_request', $dispatch_filter, 10 );
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
$running_job = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . TDBF_Database::table_jobs() . ' WHERE id = %d', (int) $job->id ) );
// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
$dispatch_body = json_decode( $captured_dispatch['args']['body'], true );
$check( 'running' === $running_job->status, 'Successful workflow dispatch transitions job to running' );
$check(
	false !== strpos( $captured_dispatch['url'], '/repos/makr-code/themisdb-builds/actions/workflows/licensed-build.yml/dispatches' )
	&& false === strpos( wp_json_encode( $dispatch_body ), $license_key )
	&& false === strpos( wp_json_encode( $dispatch_body ), 'build-audit@example.invalid' ),
	'Dispatch contract targets the right repository without raw license or PII'
);
$wpdb->update(
	TDBF_Database::table_jobs(),
	array( 'lease_expires_at' => wp_date( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ),
	array( 'id' => (int) $job->id ),
	array( '%s' ),
	array( '%d' )
);
TDBF_Dispatcher::dispatch_pending();
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
$stale_job = $wpdb->get_row( $wpdb->prepare( 'SELECT status FROM ' . TDBF_Database::table_jobs() . ' WHERE id = %d', (int) $job->id ) );
// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
$check( 'failed' === $stale_job->status, 'Expired running jobs become safely retryable' );
$wpdb->update(
	TDBF_Database::table_jobs(),
	array(
		'status'           => 'running',
		'lease_expires_at' => wp_date( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
		'last_error'       => '',
	),
	array( 'id' => (int) $job->id ),
	array( '%s', '%s', '%s' ),
	array( '%d' )
);
$manifest_token   = get_transient( 'tdbf_dispatch_token_' . (int) $job->id );
$manifest_request = new WP_REST_Request( 'GET' );
$manifest_request->set_param( 'job_id', (int) $job->id );
$manifest_request->set_param( 'token', $manifest_token );
$wpdb->update(
	TDBF_Database::table_jobs(),
	array( 'lease_expires_at' => wp_date( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ),
	array( 'id' => (int) $job->id ),
	array( '%s' ),
	array( '%d' )
);
$check( is_wp_error( TDBF_Dispatcher::get_manifest( $manifest_request ) ), 'Expired manifest lease is rejected' );
$wpdb->update(
	TDBF_Database::table_jobs(),
	array( 'lease_expires_at' => wp_date( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ),
	array( 'id' => (int) $job->id ),
	array( '%s' ),
	array( '%d' )
);
$manifest_response = TDBF_Dispatcher::get_manifest( $manifest_request );
$manifest_data     = is_wp_error( $manifest_response ) ? array() : $manifest_response->get_data();
$check( ! is_wp_error( $manifest_response ) && isset( $manifest_data['license_file'] ), 'One-time manifest exposes the active license to the authenticated build' );
$check( ! empty( $manifest_data['attempt_id'] ) && $manifest_data['attempt_id'] === $running_job->attempt_id, 'Manifest is bound to the active dispatch attempt' );
$check( is_wp_error( TDBF_Dispatcher::get_manifest( $manifest_request ) ), 'Build manifest token is single-use' );

$artifact_body   = 'licensed-build-archive';
$artifact_hash   = hash( 'sha256', $artifact_body );
$artifact_filter = static function ( $preempt, $args, $url ) use ( $artifact_body ) {
	if ( isset( $args['filename'] ) ) {
		file_put_contents( $args['filename'], $artifact_body );
	}
	return array(
		'headers'  => array(),
		'body'     => '',
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
};
add_filter( 'pre_http_request', $artifact_filter, 10, 3 );
$callback_payload   = wp_json_encode(
	array(
		'build_id'          => $request['build_id'],
		'attempt_id'        => $manifest_data['attempt_id'],
		'status'            => 'success',
		'run_id'            => 123456,
		'run_url'           => 'https://github.com/makr-code/themisdb-builds/actions/runs/123456',
		'artifact_url'      => 'https://github.com/makr-code/themisdb-builds/releases/download/v1/test.zip',
		'artifact_sha256'   => $artifact_hash,
		'artifact_filename' => 'themisdb-enterprise-test.zip',
	)
);
$callback_timestamp = time();
$callback_request   = new WP_REST_Request( 'POST', '/themisdb-build/v1/callback/' . $request['build_id'] );
$callback_request->set_param( 'build_id', $request['build_id'] );
$callback_request->set_body( $callback_payload );
$callback_request->set_header( 'X-ThemisDB-Timestamp', (string) $callback_timestamp );
$callback_request->set_header(
	'X-ThemisDB-Signature',
	'sha256=' . hash_hmac( 'sha256', $callback_timestamp . '.' . $callback_payload, THEMISDB_BUILD_CALLBACK_SECRET )
);
$invalid_callback = clone $callback_request;
$invalid_callback->set_header( 'X-ThemisDB-Signature', 'sha256=invalid' );
$check( is_wp_error( TDBF_Ingestor::handle_callback( $invalid_callback ) ), 'Callback signature is required before artifact ingestion' );
$wrong_attempt_payload               = json_decode( $callback_payload, true );
$wrong_attempt_payload['attempt_id'] = wp_generate_uuid4();
$wrong_attempt_body                  = wp_json_encode( $wrong_attempt_payload );
$wrong_attempt_callback              = new WP_REST_Request( 'POST', '/themisdb-build/v1/callback/' . $request['build_id'] );
$wrong_attempt_callback->set_param( 'build_id', $request['build_id'] );
$wrong_attempt_callback->set_body( $wrong_attempt_body );
$wrong_attempt_callback->set_header( 'X-ThemisDB-Timestamp', (string) $callback_timestamp );
$wrong_attempt_callback->set_header( 'X-ThemisDB-Signature', 'sha256=' . hash_hmac( 'sha256', $callback_timestamp . '.' . $wrong_attempt_body, THEMISDB_BUILD_CALLBACK_SECRET ) );
$check( is_wp_error( TDBF_Ingestor::handle_callback( $wrong_attempt_callback ) ), 'Callbacks from a different dispatch attempt are rejected' );
$callback_response = TDBF_Ingestor::handle_callback( $callback_request );
remove_filter( 'pre_http_request', $artifact_filter, 10 );
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
$ready_job = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM ' . TDBF_Database::table_jobs() . ' WHERE id = %d', (int) $job->id )
);
// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
$check( ! is_wp_error( $callback_response ) && 'artifact_ready' === $ready_job->status, 'Signed callback ingests and marks the artifact ready' );
$private_mode = 'Windows' === PHP_OS_FAMILY || 0600 === ( fileperms( $ready_job->artifact_path ) & 0777 );
$check( $artifact_hash === $ready_job->artifact_sha256 && is_file( $ready_job->artifact_path ) && $private_mode, 'Artifact is checksum-verified and stored non-publicly with private permissions' );
$check( is_wp_error( TDBF_Ingestor::handle_callback( $callback_request ) ) === false, 'Repeated artifact callbacks are idempotent' );
$authorized = TDBF_Downloads::authorized_job( $license_id, 1 );
$check( $authorized && (int) $authorized->id === (int) $job->id, 'Owning active-license customer can access the artifact job' );
$check( null === TDBF_Downloads::authorized_job( $license_id, 999 ), 'Foreign customer cannot access the artifact job' );
$wpdb->update(
	$wpdb->prefix . 'themisdb_licenses',
	array( 'expiry_date' => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) ),
	array( 'id' => $license_id ),
	array( '%s' ),
	array( '%d' )
);
$check( null === TDBF_Downloads::authorized_job( $license_id, 1 ), 'Expired licenses cannot access build artifacts' );
$wpdb->update(
	$wpdb->prefix . 'themisdb_licenses',
	array( 'expiry_date' => null ),
	array( 'id' => $license_id ),
	array( '%s' ),
	array( '%d' )
);
wp_set_current_user( 1 );
$check(
	false !== strpos( TDBF_Downloads::render_action( '', ThemisDB_License_Manager::get_license( $license_id ) ), 'tdbf_download_artifact' ),
	'License portal receives a protected artifact download action'
);
wp_set_current_user( 0 );
$check( '' !== TDBF_Downloads::validated_artifact_path( $ready_job->artifact_path ), 'Artifact path is constrained to protected fulfillment storage' );

$artifact_path = $ready_job->artifact_path;
$artifact_dir  = dirname( $artifact_path );
$wpdb->delete( TDBF_Database::table_jobs(), array( 'id' => (int) $job->id ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'themisdb_licenses', array( 'id' => $license_id ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'themisdb_orders', array( 'id' => $order_id ), array( '%d' ) );
if ( '' === $original_customer_id ) {
	delete_user_meta( 1, 'themisdb_customer_id' );
} else {
	update_user_meta( 1, 'themisdb_customer_id', $original_customer_id );
}
delete_transient( 'tdbf_dispatch_token_' . (int) $job->id );
if ( is_file( $artifact_path ) ) {
	wp_delete_file( $artifact_path );
}
if ( is_dir( $artifact_dir ) ) {
	@unlink( trailingslashit( $artifact_dir ) . '.htaccess' );
	@unlink( trailingslashit( $artifact_dir ) . 'index.html' );
	@rmdir( $artifact_dir );
	@rmdir( dirname( $artifact_dir ) );
	@rmdir( THEMISDB_BUILD_STORAGE_DIR );
}
foreach ( $original_options as $option_name => $option_value ) {
	if ( null === $option_value ) {
		delete_option( $option_name );
	} else {
		update_option( $option_name, $option_value );
	}
}

echo $checks . ' build fulfillment foundation checks passed.' . PHP_EOL;
