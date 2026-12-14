<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDBF_Ingestor {
	const MAX_ARTIFACT_BYTES = 1073741824;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			'themisdb-build/v1',
			'/callback/(?P<build_id>[A-Fa-f0-9-]{36})',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_callback' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function handle_callback( WP_REST_Request $request ) {
		$secret = defined( 'THEMISDB_BUILD_CALLBACK_SECRET' )
			? (string) THEMISDB_BUILD_CALLBACK_SECRET
			: '';
		if ( '' === $secret ) {
			return new WP_Error( 'callback_not_configured', 'Callback Secret fehlt.', array( 'status' => 503 ) );
		}

		$timestamp = absint( $request->get_header( 'X-ThemisDB-Timestamp' ) );
		$signature = sanitize_text_field( (string) $request->get_header( 'X-ThemisDB-Signature' ) );
		$body      = (string) $request->get_body();
		if (
			0 === $timestamp
			|| abs( time() - $timestamp ) > 5 * MINUTE_IN_SECONDS
			|| ! self::verify_signature( $secret, $timestamp, $body, $signature )
		) {
			return new WP_Error( 'invalid_callback_signature', 'Callback-Signatur ungueltig.', array( 'status' => 401 ) );
		}

		$payload  = json_decode( $body, true );
		$build_id = sanitize_text_field( (string) $request->get_param( 'build_id' ) );
		if (
			! is_array( $payload )
			|| '' === $build_id
			|| sanitize_text_field( (string) ( $payload['build_id'] ?? '' ) ) !== $build_id
		) {
			return new WP_Error( 'invalid_callback_payload', 'Callback-Daten ungueltig.', array( 'status' => 400 ) );
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$job = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . TDBF_Database::table_jobs() . ' WHERE correlation_id = %s',
				$build_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $job ) {
			return new WP_Error( 'build_not_found', 'Build-Auftrag nicht gefunden.', array( 'status' => 404 ) );
		}
		$attempt_id = sanitize_text_field( (string) ( $payload['attempt_id'] ?? '' ) );
		if ( '' === $attempt_id || ! hash_equals( (string) $job->attempt_id, $attempt_id ) ) {
			return new WP_Error( 'build_attempt_mismatch', 'Callback gehoert nicht zum aktuellen Build-Versuch.', array( 'status' => 409 ) );
		}

		$status  = sanitize_key( (string) ( $payload['status'] ?? '' ) );
		$run_id  = absint( $payload['run_id'] ?? 0 );
		$run_url = esc_url_raw( (string) ( $payload['run_url'] ?? '' ) );
		if ( 'artifact_ready' === $job->status ) {
			return rest_ensure_response(
				array(
					'accepted'  => true,
					'duplicate' => true,
				)
			);
		}
		if ( ! in_array( $status, array( 'success', 'failure', 'cancelled' ), true ) ) {
			return new WP_Error( 'invalid_build_status', 'Build-Status ungueltig.', array( 'status' => 422 ) );
		}
		if ( 'running' !== $job->status ) {
			return new WP_Error( 'build_not_running', 'Build ist nicht im laufenden Zustand.', array( 'status' => 409 ) );
		}

		$wpdb->update(
			TDBF_Database::table_jobs(),
			array(
				'github_run_id'     => $run_id,
				'github_run_url'    => $run_url,
				'artifact_url'      => esc_url_raw( (string) ( $payload['artifact_url'] ?? '' ) ),
				'artifact_filename' => sanitize_file_name( (string) ( $payload['artifact_filename'] ?? '' ) ),
				'artifact_sha256'   => strtolower( sanitize_text_field( (string) ( $payload['artifact_sha256'] ?? '' ) ) ),
			),
			array( 'id' => (int) $job->id ),
			array( '%d', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		if ( 'success' !== $status ) {
			self::mark_failed( (int) $job->id, 'GitHub Build: ' . $status );
			return rest_ensure_response(
				array(
					'accepted' => true,
					'status'   => 'failed',
				)
			);
		}

		$claimed = $wpdb->update(
			TDBF_Database::table_jobs(),
			array(
				'status'     => 'ingesting',
				'updated_at' => current_time( 'mysql' ),
			),
			array(
				'id'     => (int) $job->id,
				'status' => 'running',
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( 1 !== (int) $claimed ) {
			return new WP_Error( 'callback_claim_failed', 'Build wird bereits verarbeitet.', array( 'status' => 409 ) );
		}

		$result = self::ingest_artifact( $job, $payload );
		if ( is_wp_error( $result ) ) {
			self::mark_failed( (int) $job->id, $result->get_error_message() );
			return $result;
		}

		return rest_ensure_response(
			array(
				'accepted' => true,
				'status'   => 'artifact_ready',
				'sha256'   => $result['sha256'],
			)
		);
	}

	public static function retry_job( $job_id ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$job = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . TDBF_Database::table_jobs() . ' WHERE id = %d',
				absint( $job_id )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $job || 'failed' !== $job->status ) {
			return new WP_Error( 'retry_not_allowed', 'Nur fehlgeschlagene Jobs koennen wiederholt werden.' );
		}

		if ( '' === $job->artifact_url || '' === $job->artifact_sha256 ) {
			$queued = $wpdb->update(
				TDBF_Database::table_jobs(),
				array(
					'status'     => 'pending_dispatch',
					'last_error' => '',
					'updated_at' => current_time( 'mysql' ),
				),
				array(
					'id'     => (int) $job->id,
					'status' => 'failed',
				),
				array( '%s', '%s', '%s' ),
				array( '%d', '%s' )
			);
			return 1 === (int) $queued ? true : new WP_Error( 'retry_claim_failed', 'Dispatch-Retry konnte nicht gestartet werden.' );
		}

		$claimed = $wpdb->update(
			TDBF_Database::table_jobs(),
			array(
				'status'     => 'ingesting',
				'last_error' => '',
				'updated_at' => current_time( 'mysql' ),
			),
			array(
				'id'     => (int) $job->id,
				'status' => 'failed',
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( 1 !== (int) $claimed ) {
			return new WP_Error( 'retry_claim_failed', 'Artifact-Retry konnte nicht gestartet werden.' );
		}

		$result = self::ingest_artifact(
			$job,
			array(
				'artifact_url'      => $job->artifact_url,
				'artifact_sha256'   => $job->artifact_sha256,
				'artifact_filename' => $job->artifact_filename,
			)
		);
		if ( is_wp_error( $result ) ) {
			self::mark_failed( (int) $job->id, $result->get_error_message() );
			return $result;
		}
		return true;
	}

	public static function validate_storage_configuration() {
		$root = self::storage_root();
		return is_wp_error( $root ) ? $root : true;
	}

	private static function ingest_artifact( $job, $payload ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$url           = esc_url_raw( (string) ( $payload['artifact_url'] ?? '' ) );
		$expected_hash = strtolower( sanitize_text_field( (string) ( $payload['artifact_sha256'] ?? '' ) ) );
		$filename      = sanitize_file_name( (string) ( $payload['artifact_filename'] ?? '' ) );

		if ( ! self::is_allowed_github_url( $url ) ) {
			return new WP_Error( 'artifact_host_blocked', 'Artifact-Host ist nicht erlaubt.' );
		}
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected_hash ) ) {
			return new WP_Error( 'artifact_checksum_invalid', 'Artifact SHA-256 fehlt oder ist ungueltig.' );
		}
		if ( '' === $filename || ! preg_match( '/\.(zip|tar\.gz|7z)$/i', $filename ) ) {
			return new WP_Error( 'artifact_filename_invalid', 'Artifact-Dateiname ist ungueltig.' );
		}

		$temp_file = wp_tempnam( $filename );
		$args      = array(
			'timeout'             => 120,
			'redirection'         => 3,
			'reject_unsafe_urls'  => true,
			'stream'              => true,
			'filename'            => $temp_file,
			'limit_response_size' => self::MAX_ARTIFACT_BYTES + 1,
		);
		$token     = trim( (string) get_option( 'themisdb_github_bridge_token', '' ) );
		if ( '' !== $token ) {
			$args['headers'] = array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/octet-stream',
			);
		}

		$response = wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			@unlink( $temp_file );
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status || ! is_file( $temp_file ) ) {
			@unlink( $temp_file );
			return new WP_Error( 'artifact_download_failed', 'Artifact konnte nicht geladen werden.', array( 'status' => $status ) );
		}

		$size = (int) filesize( $temp_file );
		if ( $size <= 0 || $size > self::MAX_ARTIFACT_BYTES ) {
			@unlink( $temp_file );
			return new WP_Error( 'artifact_size_invalid', 'Artifact-Groesse ist ungueltig.' );
		}
		$actual_hash = strtolower( hash_file( 'sha256', $temp_file ) );
		if ( ! hash_equals( $expected_hash, $actual_hash ) ) {
			@unlink( $temp_file );
			return new WP_Error( 'artifact_checksum_mismatch', 'Artifact-Checksumme stimmt nicht ueberein.' );
		}

		$target_dir = self::artifact_directory( (int) $job->license_id, $job->correlation_id );
		if ( is_wp_error( $target_dir ) ) {
			@unlink( $temp_file );
			return $target_dir;
		}
		if ( ! wp_mkdir_p( $target_dir ) ) {
			@unlink( $temp_file );
			return new WP_Error( 'artifact_directory_failed', 'Artifact-Verzeichnis konnte nicht erstellt werden.' );
		}
		if (
			false === file_put_contents( trailingslashit( $target_dir ) . '.htaccess', "Require all denied\n" )
			|| false === file_put_contents( trailingslashit( $target_dir ) . 'index.html', '' )
		) {
			@unlink( $temp_file );
			return new WP_Error( 'artifact_protection_failed', 'Artifact-Schutzdateien konnten nicht erstellt werden.' );
		}
		$target_path = trailingslashit( $target_dir ) . wp_unique_filename( $target_dir, $filename );
		if ( ! rename( $temp_file, $target_path ) ) {
			@unlink( $temp_file );
			return new WP_Error( 'artifact_move_failed', 'Artifact konnte nicht sicher gespeichert werden.' );
		}
		chmod( $target_path, 0600 );

		global $wpdb;
		$stored = $wpdb->update(
			TDBF_Database::table_jobs(),
			array(
				'status'            => 'artifact_ready',
				'artifact_url'      => $url,
				'artifact_filename' => $filename,
				'artifact_path'     => $target_path,
				'artifact_sha256'   => $actual_hash,
				'artifact_size'     => $size,
				'completed_at'      => current_time( 'mysql' ),
				'updated_at'        => current_time( 'mysql' ),
				'last_error'        => '',
			),
			array(
				'id'     => (int) $job->id,
				'status' => 'ingesting',
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( 1 !== (int) $stored ) {
			@unlink( $target_path );
			return new WP_Error( 'artifact_store_race', 'Artifact-Status konnte nicht atomar gespeichert werden.' );
		}

		return array(
			'path'   => $target_path,
			'sha256' => $actual_hash,
			'size'   => $size,
		);
	}

	private static function artifact_directory( $license_id, $correlation_id ) {
		$root = self::storage_root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		return trailingslashit( $root ) .
			absint( $license_id ) . '/' . sanitize_file_name( $correlation_id );
	}

	private static function storage_root() {
		$root        = defined( 'THEMISDB_BUILD_STORAGE_DIR' )
			? (string) THEMISDB_BUILD_STORAGE_DIR
			: '';
		$root        = wp_normalize_path( $root );
		$web_root    = wp_normalize_path( untrailingslashit( ABSPATH ) ) . '/';
		$is_absolute = path_is_absolute( $root ) || (bool) preg_match( '/^[A-Za-z]:\//', $root );
		if (
			'' === $root
			|| ! $is_absolute
			|| 0 === strpos( trailingslashit( $root ), $web_root )
		) {
			return new WP_Error( 'artifact_storage_not_external', 'THEMISDB_BUILD_STORAGE_DIR muss absolut und ausserhalb des WordPress-Webroots liegen.' );
		}
		return untrailingslashit( $root );
	}

	private static function is_allowed_github_url( $url ) {
		$parts   = wp_parse_url( $url );
		$host    = strtolower( (string) ( $parts['host'] ?? '' ) );
		$allowed = array( 'api.github.com', 'github.com', 'objects.githubusercontent.com' );
		return 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& (
				in_array( $host, $allowed, true )
				|| substr( $host, -strlen( '.githubusercontent.com' ) ) === '.githubusercontent.com'
			);
	}

	private static function verify_signature( $secret, $timestamp, $body, $signature ) {
		$expected = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
		return hash_equals( $expected, $signature );
	}

	private static function mark_failed( $job_id, $message ) {
		global $wpdb;
		$wpdb->update(
			TDBF_Database::table_jobs(),
			array(
				'status'     => 'failed',
				'last_error' => sanitize_text_field( $message ),
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => absint( $job_id ) ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}
}
