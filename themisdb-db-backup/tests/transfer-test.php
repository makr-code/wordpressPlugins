<?php

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_readable( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php transfer-test.php /path/to/wp-load.php\n" );
	exit( 1 );
}

require $argv[1];

$checks = 0;
function transfer_check( $condition, $message ) {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
	++$checks;
	echo 'PASS: ' . $message . PHP_EOL;
}

ThemisDB_DB_Transfer_Service::init_options();
transfer_check( class_exists( 'ThemisDB_DB_Transfer_Client' ), 'Transfer client is loaded' );
transfer_check( class_exists( 'ThemisDB_DB_Transfer_Receiver' ), 'Transfer receiver is loaded' );
transfer_check( ThemisDB_DB_Transfer_Service::preserve_option( 'themisdb_github_bridge_token' ), 'Credential options are target-preserved' );
transfer_check(ThemisDB_DB_Transfer_Service::preserve_option('themisdb_license_key'), 'License credential options are target-preserved');
transfer_check( ! ThemisDB_DB_Transfer_Service::preserve_option( 'themisdb_support_admin_email' ), 'Normal domain options remain transferable' );
transfer_check(ThemisDB_DB_Transfer_Service::valid_secret('A1' . wp_generate_password(40, true, true)), 'Strong transfer secrets are accepted');
transfer_check(!ThemisDB_DB_Transfer_Service::valid_secret('password'), 'Weak transfer secrets are rejected');

$secret = 'A1-transfer-secret-' . wp_generate_password(24, false, false);
$source = untrailingslashit( site_url( '/' ) );
update_option( 'themisdb_db_backup_receiver_secret', $secret, false );
update_option( 'themisdb_db_backup_receiver_source', $source, false );
update_option( 'themisdb_db_backup_receiver_enabled', 1, false );
update_option( 'themisdb_github_bridge_token', 'target-token-must-survive', false );
update_option(ThemisDB_DB_Transfer_Client::JOB_OPTION, array('id' => 'source-control-state', 'status' => 'preparing'), false);
$old_license_meta = get_user_meta(1, 'themisdb_support_license_key', true);
update_user_meta(1, 'themisdb_support_license_key', 'target-license-key-must-survive');

$body      = wp_json_encode( array( 'transfer_id' => 'auth-check' ) );
$timestamp = time();
$request   = new WP_REST_Request( 'POST' );
$request->set_body( $body );
$request->set_header( 'X-ThemisDB-Timestamp', (string) $timestamp );
$request->set_header( 'X-ThemisDB-Signature', ThemisDB_DB_Transfer_Service::sign( $secret, $timestamp, $body ) );
$request->set_header( 'X-ThemisDB-Source', $source );
transfer_check( true === ThemisDB_DB_Transfer_Receiver::auth_callback( $request ), 'Receiver accepts a correctly signed source request' );
transfer_check( is_wp_error( ThemisDB_DB_Transfer_Receiver::auth_callback( $request ) ), 'Receiver rejects replayed transfer signatures' );
$different_route = new WP_REST_Request( 'POST', '/themisdb-backup/v1/transfers/auth-check/verify' );
$different_route->set_body( $body );
$different_route->set_header( 'X-ThemisDB-Timestamp', (string) $timestamp );
$different_route->set_header( 'X-ThemisDB-Signature', ThemisDB_DB_Transfer_Service::sign( $secret, $timestamp, $body ) );
$different_route->set_header( 'X-ThemisDB-Source', $source );
transfer_check(
	true === ThemisDB_DB_Transfer_Receiver::auth_callback( $different_route ),
	'Replay protection scopes identical signed bodies to the request route'
);

$sql_path = trailingslashit( sys_get_temp_dir() ) . 'themisdb-transfer-' . wp_generate_password( 8, false, false ) . '.sql';
$method   = new ReflectionMethod( 'ThemisDB_DB_Backup_Service', 'write_sql_dump' );
$method->setAccessible( true );
$exported = $method->invoke(null, $sql_path, true);
if (is_wp_error($exported)) {
	fwrite(STDERR, $exported->get_error_message() . PHP_EOL);
}
transfer_check(true === $exported, 'Transfer-safe SQL export succeeds');
$sql = (string) file_get_contents( $sql_path );
transfer_check( false === strpos( $sql, 'target-token-must-survive' ), 'Transfer SQL excludes target-bound secrets' );
transfer_check(false === strpos($sql, 'source-control-state'), 'Transfer SQL excludes source push control state');
transfer_check(false !== strpos($sql, 'target-license-key-must-survive'), 'Transfer SQL keeps the source license/user graph coherent');
$table_method = new ReflectionMethod('ThemisDB_DB_Backup_Service', 'get_dump_tables');
$table_method->setAccessible(true);
$actual_tables = $table_method->invoke(null, true);
$actual_zip_path = trailingslashit(sys_get_temp_dir()) . 'themisdb-transfer-generated-' . wp_generate_password(8, false, false) . '.zip';
$actual_zip = new ZipArchive();
$actual_zip->open($actual_zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$actual_zip->addFile($sql_path, 'dump.sql');
$actual_zip->close();
transfer_check(
	true === ThemisDB_DB_Transfer_Restore::validate_sql_dump($actual_zip_path, array('tables' => $actual_tables)),
	'Actual generated transfer dump passes structural SQL validation'
);
@unlink($actual_zip_path);
@unlink( $sql_path );

$parser_table = $GLOBALS['wpdb']->prefix . 'tdbt_parser_' . strtolower(wp_generate_password(6, false, false));
$parser_sql = trailingslashit(sys_get_temp_dir()) . 'themisdb-transfer-parser-' . wp_generate_password(8, false, false) . '.sql';
file_put_contents(
    $parser_sql,
    "CREATE TABLE `{$parser_table}` (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, value varchar(50), PRIMARY KEY (id));\n" .
    "INSERT INTO `{$parser_table}` (`value`) VALUES ('quoted;value');\n"
);
$import_method = new ReflectionMethod('ThemisDB_DB_Transfer_Restore', 'import_sql');
$import_method->setAccessible(true);
transfer_check(true === $import_method->invoke(null, $parser_sql), 'Restore SQL parser imports complete statements including quoted semicolons');
$parser_value = $GLOBALS['wpdb']->get_var("SELECT value FROM `{$parser_table}` LIMIT 1");
transfer_check('quoted;value' === $parser_value, 'Restore SQL parser preserves quoted semicolons');
$GLOBALS['wpdb']->query("DROP TABLE IF EXISTS `{$parser_table}`");
@unlink($parser_sql);

$foreign_prefix = 'source_';
$table_suffix = 'tdbt_prefix_' . strtolower(wp_generate_password(6, false, false));
$foreign_table = $foreign_prefix . $table_suffix;
$target_table = $GLOBALS['wpdb']->prefix . $table_suffix;
$prefix_sql = trailingslashit(sys_get_temp_dir()) . 'themisdb-transfer-prefix-' . wp_generate_password(8, false, false) . '.sql';
file_put_contents(
	$prefix_sql,
	"DROP TABLE IF EXISTS `{$foreign_table}`;\n" .
	"CREATE TABLE `{$foreign_table}` (id bigint NOT NULL PRIMARY KEY, value varchar(50));\n" .
	"INSERT INTO `{$foreign_table}` (`id`, `value`) VALUES (1, 'prefix-rewritten');\n"
);
$prefix_zip_path = trailingslashit(sys_get_temp_dir()) . 'themisdb-transfer-prefix-' . wp_generate_password(8, false, false) . '.zip';
$prefix_zip = new ZipArchive();
$prefix_zip->open($prefix_zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$prefix_zip->addFile($prefix_sql, 'dump.sql');
$prefix_zip->close();
$prefix_manifest = array(
	'table_prefix' => $foreign_prefix,
	'tables' => array($foreign_table),
);
transfer_check(
	true === ThemisDB_DB_Transfer_Restore::validate_sql_dump($prefix_zip_path, $prefix_manifest),
	'Transfer verifier accepts a structurally safe foreign WordPress table prefix'
);
$imported_prefix = $import_method->invoke(null, $prefix_sql, array($foreign_table), $foreign_prefix);
transfer_check(true === $imported_prefix, 'Restore maps foreign table names to the target WordPress prefix');
$prefix_value = $GLOBALS['wpdb']->get_var("SELECT value FROM `{$target_table}` LIMIT 1");
transfer_check('prefix-rewritten' === $prefix_value, 'Prefix-mapped restore preserves imported row data');
$GLOBALS['wpdb']->query("DROP TABLE IF EXISTS `{$target_table}`");
@unlink($prefix_zip_path);
@unlink($prefix_sql);

$replace_method = new ReflectionMethod('ThemisDB_DB_Transfer_Restore', 'replace_value');
$replace_method->setAccessible(true);
$serialized = serialize(array('url' => 'https://source.example/path'));
$replaced = $replace_method->invoke(null, $serialized, array('https://source.example' => 'https://target.example'));
transfer_check(false !== strpos($replaced, 'https://target.example/path'), 'Serialized URL values are rewritten safely');

$zip_path = trailingslashit( sys_get_temp_dir() ) . 'themisdb-transfer-' . wp_generate_password( 8, false, false ) . '.zip';
$zip      = new ZipArchive();
transfer_check( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Transfer test ZIP opens' );
$dummy_table = $GLOBALS['wpdb']->prefix . 'tdbt_receiver_dummy';
$zip->addFromString(
	'dump.sql',
	"SET NAMES utf8mb4;\nDROP TABLE IF EXISTS `{$dummy_table}`;\nCREATE TABLE `{$dummy_table}` (id bigint NOT NULL PRIMARY KEY);\nINSERT INTO `{$dummy_table}` (`id`) VALUES (1);\n"
);
$zip->addFromString(
	'backup-meta.json',
	wp_json_encode(
		array(
			'transfer_safe' => true,
			'table_prefix'  => $GLOBALS['wpdb']->prefix,
			'tables'        => array( $dummy_table ),
		)
	)
);
$zip->close();
$binary      = (string) file_get_contents( $zip_path );
$validation = ThemisDB_DB_Transfer_Restore::validate_sql_dump(
	$zip_path,
	array( 'tables' => array( $dummy_table ) )
);
if ( is_wp_error( $validation ) ) {
	fwrite( STDERR, $validation->get_error_message() . PHP_EOL );
}
transfer_check( true === $validation, 'Transfer verifier allows only expected WordPress table statements' );
$blocked_zip_path = trailingslashit( sys_get_temp_dir() ) . 'themisdb-transfer-blocked-' . wp_generate_password( 8, false, false ) . '.zip';
$blocked_zip = new ZipArchive();
$blocked_zip->open( $blocked_zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$blocked_zip->addFromString( 'dump.sql', "ALTER TABLE `{$dummy_table}` ADD COLUMN unsafe varchar(1);\n" );
$blocked_zip->close();
transfer_check(
	is_wp_error( ThemisDB_DB_Transfer_Restore::validate_sql_dump( $blocked_zip_path, array( 'tables' => array( $dummy_table ) ) ) ),
	'Transfer verifier rejects destructive unallowlisted SQL verbs'
);
@unlink( $blocked_zip_path );
$chunks      = str_split( $binary, ThemisDB_DB_Transfer_Service::CHUNK_SIZE );
$transfer_id = strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
$manifest    = array(
	'transfer_id'    => $transfer_id,
	'sha256'         => hash( 'sha256', $binary ),
	'size'           => strlen( $binary ),
	'chunks'         => count( $chunks ),
	'site_url'       => site_url( '/' ),
	'home_url'       => home_url( '/' ),
	'wp_version'     => get_bloginfo( 'version' ),
	'plugin_version' => THEMISDB_DB_BACKUP_VERSION,
	'table_prefix'   => $GLOBALS['wpdb']->prefix,
);
$begin       = new WP_REST_Request( 'POST' );
$begin->set_body( wp_json_encode( $manifest ) );
$begin_result = ThemisDB_DB_Transfer_Receiver::begin( $begin );
transfer_check( ! is_wp_error( $begin_result ), 'Receiver starts a chunked transfer' );
foreach ( $chunks as $index => $chunk ) {
	$chunk_request = new WP_REST_Request( 'PUT' );
	$chunk_request->set_param( 'id', $transfer_id );
	$chunk_request->set_param( 'chunk', $index );
	$chunk_request->set_header( 'X-ThemisDB-Chunk-SHA256', hash( 'sha256', $chunk ) );
	$chunk_request->set_body( $chunk );
	$chunk_result = ThemisDB_DB_Transfer_Receiver::upload_chunk( $chunk_request );
	transfer_check( ! is_wp_error( $chunk_result ), 'Receiver accepts chunk ' . $index );
}
$replay_chunk = new WP_REST_Request('PUT');
$replay_chunk->set_param('id', $transfer_id);
$replay_chunk->set_param('chunk', 0);
$replay_chunk->set_header('X-ThemisDB-Chunk-SHA256', 'invalid');
$replay_chunk->set_body('');
transfer_check(is_wp_error(ThemisDB_DB_Transfer_Receiver::upload_chunk($replay_chunk)), 'Receiver rejects invalid or empty chunk hashes');
$verify = new WP_REST_Request( 'POST' );
$verify->set_param( 'id', $transfer_id );
$verified = ThemisDB_DB_Transfer_Receiver::verify( $verify );
transfer_check( ! is_wp_error( $verified ), 'Receiver verifies merged package hash and manifest' );
$job = ThemisDB_DB_Transfer_Service::job( $transfer_id );
transfer_check( $job && 'verified' === $job['status'], 'Verified transfer is ready for manual approval' );
$approved = ThemisDB_DB_Transfer_Restore::approve($transfer_id);
transfer_check(!is_wp_error($approved) && 'approved' === ThemisDB_DB_Transfer_Service::job($transfer_id)['status'], 'Receiver requires an explicit approval state before apply');

$resume_path = trailingslashit(sys_get_temp_dir()) . 'themisdb-resume-' . wp_generate_password(8, false, false) . '.bin';
file_put_contents($resume_path, 'resumable-transfer-chunk');
update_option('themisdb_db_backup_remote_secret', $secret, false);
update_option(
	ThemisDB_DB_Transfer_Client::JOB_OPTION,
	array(
		'id' => strtolower(str_replace('-', '', wp_generate_uuid4())),
		'status' => 'uploading',
		'remote_url' => 'https://target.example/wp-json/themisdb-backup/v1',
		'snapshot_path' => $resume_path,
		'chunk' => 0,
		'chunks' => 1,
		'sha256' => hash_file('sha256', $resume_path),
		'size' => filesize($resume_path),
	)
);
$failed_push_filter = static function () {
	return array(
		'headers'  => array(),
		'body'     => '{"error":"temporary"}',
		'response' => array( 'code' => 503, 'message' => 'Unavailable' ),
		'cookies'  => array(),
	);
};
add_filter( 'pre_http_request', $failed_push_filter );
ThemisDB_DB_Transfer_Client::process_queued();
remove_filter( 'pre_http_request', $failed_push_filter );
$retry_job = ThemisDB_DB_Transfer_Client::get_job();
transfer_check( 'uploading' === ( $retry_job['status'] ?? '' ) && 1 === (int) ( $retry_job['attempts'] ?? 0 ), 'Transient upload failure remains resumable' );

$push_filter = static function () {
	return array(
		'headers' => array(),
		'body' => '{"ok":true}',
		'response' => array('code' => 200, 'message' => 'OK'),
		'cookies' => array(),
	);
};
add_filter('pre_http_request', $push_filter);
transfer_check(
	is_array(ThemisDB_DB_Transfer_Client::test_connection('https://target.example/wp-json/themisdb-backup/v1', $secret)),
	'Admin connection test validates the signed remote receiver'
);
ThemisDB_DB_Transfer_Client::process_queued();
remove_filter('pre_http_request', $push_filter);
$push_job = ThemisDB_DB_Transfer_Client::get_job();
transfer_check('verified' === ($push_job['status'] ?? ''), 'Background push resumes and verifies a bounded chunk batch');

@unlink( $zip_path );
@unlink($resume_path);
@unlink( ThemisDB_DB_Transfer_Service::package_path( $transfer_id ) );
$transfer_dir = trailingslashit( ThemisDB_DB_Transfer_Service::get_transfer_dir() );
@unlink( $transfer_dir . $transfer_id . '.json' );
$iterator = is_dir( $transfer_dir . $transfer_id )
	? new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $transfer_dir . $transfer_id, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST )
	: array();
foreach ( $iterator as $file ) {
	$file->isDir() ? @rmdir( $file->getPathname() ) : @unlink( $file->getPathname() );
}
@rmdir( $transfer_dir . $transfer_id );

delete_transient( 'tdbt_nonce_' . md5( $timestamp . '|' . ThemisDB_DB_Transfer_Service::sign( $secret, $timestamp, $body ) ) );
delete_option( 'themisdb_db_backup_receiver_secret' );
delete_option( 'themisdb_db_backup_receiver_source' );
delete_option( 'themisdb_db_backup_receiver_enabled' );
delete_option( 'themisdb_github_bridge_token' );
delete_option(ThemisDB_DB_Transfer_Client::JOB_OPTION);
wp_clear_scheduled_hook(ThemisDB_DB_Transfer_Client::CRON_HOOK);
if ('' === $old_license_meta) {
	delete_user_meta(1, 'themisdb_support_license_key');
} else {
	update_user_meta(1, 'themisdb_support_license_key', $old_license_meta);
}

echo $checks . ' transfer checks passed.' . PHP_EOL;
