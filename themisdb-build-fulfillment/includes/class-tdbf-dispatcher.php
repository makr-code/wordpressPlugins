<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDBF_Dispatcher {
	const CRON_HOOK = 'themisdb_build_fulfillment_dispatch';

	public static function activate() {
		self::init();
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::CRON_HOOK );
		}
	}

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'dispatch_pending' ) );
		add_filter(
			'tdbf_dispatch_settings',
			array( __CLASS__, 'merge_constant_settings' )
		);
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::CRON_HOOK );
		}
	}

	public static function register_routes() {
		register_rest_route(
			'themisdb-build/v1',
			'/manifest/(?P<job_id>\d+)/(?P<token>[A-Za-z0-9_-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_manifest' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'job_id' => array( 'sanitize_callback' => 'absint' ),
					'token'  => array( 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);
	}

	public static function dispatch_pending( $limit = 10 ) {
		global $wpdb;

		if ( ! class_exists( 'ThemisDB_GitHub_Client' ) ) {
			return 0;
		}
		self::recover_stale_jobs();

		$table = TDBF_Database::table_jobs();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is fixed by the plugin prefix.
		$jobs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s ORDER BY created_at ASC LIMIT %d",
				'pending_dispatch',
				max( 1, absint( $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$dispatched = 0;
		foreach ( $jobs as $job ) {
			$result = self::dispatch_job_id( (int) $job->id );
			if ( true === $result ) {
				++$dispatched;
			}
		}

		return $dispatched;
	}

	public static function dispatch_job_id( $job_id ) {
		$job_id = absint( $job_id );
		if ( ! self::claim_job( $job_id ) ) {
			return new WP_Error( 'dispatch_claim_failed', 'Build-Job konnte nicht geclaimed werden.' );
		}

		$job = self::get_job( $job_id );
		if ( ! $job ) {
			return new WP_Error( 'build_not_found', 'Build-Job nicht gefunden.' );
		}
		$result = self::dispatch_job( $job );
		if ( is_wp_error( $result ) ) {
			self::fail_dispatch( $job_id, $result->get_error_message() );
		}
		return $result;
	}

	public static function get_manifest( WP_REST_Request $request ) {
		$job_id = absint( $request->get_param( 'job_id' ) );
		$token  = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$job    = self::get_job( $job_id );

		if (
			! $job
			|| ! in_array( $job->status, array( 'dispatching', 'running' ), true )
			|| ! hash_equals( $job->build_token_hash, TDBF_Jobs::hash_token( $token ) )
			|| empty( $job->lease_expires_at )
			|| (string) $job->lease_expires_at <= current_time( 'mysql' )
		) {
			return new WP_Error( 'manifest_forbidden', 'Manifest nicht verfuegbar.', array( 'status' => 403 ) );
		}

		global $wpdb;
		$claimed = $wpdb->update(
			TDBF_Database::table_jobs(),
			array(
				'manifest_accessed_at'  => current_time( 'mysql' ),
				'manifest_access_count' => (int) $job->manifest_access_count + 1,
				'updated_at'            => current_time( 'mysql' ),
			),
			array(
				'id'                    => $job_id,
				'build_token_hash'      => TDBF_Jobs::hash_token( $token ),
				'manifest_access_count' => 0,
			),
			array( '%s', '%d', '%s' ),
			array( '%d', '%s', '%d' )
		);
		if ( 1 !== (int) $claimed ) {
			return new WP_Error( 'manifest_consumed', 'Manifest wurde bereits verwendet.', array( 'status' => 410 ) );
		}

		$license = class_exists( 'ThemisDB_License_Manager' )
			? ThemisDB_License_Manager::get_license( (int) $job->license_id )
			: null;
		if (
			! is_array( $license )
			|| 'active' !== ( $license['license_status'] ?? '' )
			|| ( ! empty( $license['expiry_date'] ) && (string) $license['expiry_date'] < wp_date( 'Y-m-d' ) )
		) {
			return new WP_Error( 'license_inactive', 'Lizenz ist nicht mehr aktiv.', array( 'status' => 403 ) );
		}

		delete_transient( 'tdbf_dispatch_token_' . $job_id );
		return rest_ensure_response(
			array(
				'build_id'           => $job->correlation_id,
				'attempt_id'         => $job->attempt_id,
				'order_id'           => (int) $job->order_id,
				'license_id'         => (int) $job->license_id,
				'edition'            => $job->product_edition,
				'entitlements'       => array(
					'max_nodes'      => (int) $license['max_nodes'],
					'max_cores'      => (int) $license['max_cores'],
					'max_storage_gb' => (int) $license['max_storage_gb'],
				),
				'license_file'       => is_array( $license['license_file_data'] ?? null )
					? $license['license_file_data']
					: json_decode( (string) ( $license['license_file_data'] ?? '' ), true ),
				'required_callbacks' => array(
					'wordpress_callback' => rest_url( 'themisdb-build/v1/callback/' . $job->correlation_id ),
				),
			)
		);
	}

	public static function settings() {
		$defaults = array(
			'repository' => (string) get_option( 'tdbf_github_repository', get_option( 'themisdb_github_bridge_repository', '' ) ),
			'workflow'   => (string) get_option( 'tdbf_github_workflow', 'build-licensed-release.yml' ),
			'ref'        => (string) get_option( 'tdbf_github_ref', 'main' ),
		);
		return apply_filters( 'tdbf_dispatch_settings', $defaults );
	}

	public static function merge_constant_settings( $settings ) {
		if ( defined( 'THEMISDB_BUILD_GITHUB_REPOSITORY' ) ) {
			$settings['repository'] = THEMISDB_BUILD_GITHUB_REPOSITORY;
		}
		if ( defined( 'THEMISDB_BUILD_GITHUB_WORKFLOW' ) ) {
			$settings['workflow'] = THEMISDB_BUILD_GITHUB_WORKFLOW;
		}
		if ( defined( 'THEMISDB_BUILD_GITHUB_REF' ) ) {
			$settings['ref'] = THEMISDB_BUILD_GITHUB_REF;
		}
		return $settings;
	}

	private static function dispatch_job( $job ) {
		$settings = self::settings();
		$repo     = trim( (string) ( $settings['repository'] ?? '' ) );
		$workflow = trim( (string) ( $settings['workflow'] ?? '' ) );
		$ref      = trim( (string) ( $settings['ref'] ?? '' ) );
		$token    = trim( (string) get_option( 'themisdb_github_bridge_token', '' ) );
		if (
			! preg_match( '/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repo )
			|| '' === $workflow
			|| '' === $ref
			|| '' === $token
		) {
			return new WP_Error( 'dispatch_not_configured', 'GitHub Build Repository, Workflow, Ref oder Bridge-Token fehlt.' );
		}

		$private_check = self::verify_private_repository( $repo, $token );
		if ( is_wp_error( $private_check ) ) {
			return $private_check;
		}
		if (
			! defined( 'THEMISDB_BUILD_CALLBACK_SECRET' )
			|| '' === trim( (string) THEMISDB_BUILD_CALLBACK_SECRET )
		) {
			return new WP_Error( 'callback_not_configured', 'THEMISDB_BUILD_CALLBACK_SECRET fehlt.' );
		}
		$storage_check = TDBF_Ingestor::validate_storage_configuration();
		if ( is_wp_error( $storage_check ) ) {
			return $storage_check;
		}

		$build_token  = self::rotate_build_token( (int) $job->id );
		$manifest_url = rest_url(
			'themisdb-build/v1/manifest/' . (int) $job->id . '/' . rawurlencode( $build_token )
		);
		if ( 'production' === wp_get_environment_type() && 'https' !== wp_parse_url( $manifest_url, PHP_URL_SCHEME ) ) {
			return new WP_Error( 'insecure_manifest_url', 'Build-Manifest-URL ist in Produktion nicht HTTPS.' );
		}
		list( $owner, $repository_name ) = array_map( 'trim', explode( '/', $repo, 2 ) );
		$url                             = sprintf(
			'https://api.github.com/repos/%s/%s/actions/workflows/%s/dispatches',
			rawurlencode( $owner ),
			rawurlencode( $repository_name ),
			rawurlencode( $workflow )
		);
		$response                        = ThemisDB_GitHub_Client::request(
			'POST',
			$url,
			array(
				'token' => $token,
				'body'  => wp_json_encode(
					array(
						'ref'    => $ref,
						'inputs' => array(
							'build_id'     => $job->correlation_id,
							'attempt_id'   => $job->attempt_id,
							'manifest_url' => $manifest_url,
						),
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = (int) ( $response['status_code'] ?? 0 );
		if ( 204 !== $status ) {
			$message = (string) ( $response['json']['message'] ?? $response['body'] ?? '' );
			return new WP_Error( 'github_dispatch_failed', '' !== $message ? $message : 'GitHub Workflow konnte nicht gestartet werden.' );
		}

		global $wpdb;
		$wpdb->update(
			TDBF_Database::table_jobs(),
			array(
				'status'            => 'running',
				'github_repository' => $repo,
				'github_workflow'   => $workflow,
				'github_ref'        => $ref,
				'dispatched_at'     => current_time( 'mysql' ),
				'updated_at'        => current_time( 'mysql' ),
				'last_error'        => '',
				'lease_expires_at'  => wp_date( 'Y-m-d H:i:s', time() + 6 * HOUR_IN_SECONDS ),
			),
			array(
				'id'     => (int) $job->id,
				'status' => 'dispatching',
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
		return true;
	}

	private static function claim_job( $job_id ) {
		global $wpdb;
		$current = self::get_job( $job_id );
		if ( ! $current ) {
			return false;
		}
		$result = $wpdb->update(
			TDBF_Database::table_jobs(),
			array(
				'status'                => 'dispatching',
				'attempt_id'            => wp_generate_uuid4(),
				'attempt_started_at'    => current_time( 'mysql' ),
				'lease_expires_at'      => wp_date( 'Y-m-d H:i:s', time() + 30 * MINUTE_IN_SECONDS ),
				'manifest_accessed_at'  => null,
				'manifest_access_count' => 0,
				'attempts'              => (int) $current->attempts + 1,
				'updated_at'            => current_time( 'mysql' ),
			),
			array(
				'id'     => $job_id,
				'status' => 'pending_dispatch',
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' ),
			array( '%d', '%s' )
		);
		return 1 === (int) $result;
	}

	private static function recover_stale_jobs() {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . TDBF_Database::table_jobs() . ' SET status = %s, last_error = %s, updated_at = %s WHERE status IN (%s,%s,%s) AND lease_expires_at IS NOT NULL AND lease_expires_at < %s',
				'failed',
				'Build lease expired before completion.',
				current_time( 'mysql' ),
				'dispatching',
				'running',
				'ingesting',
				current_time( 'mysql' )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	}

	private static function verify_private_repository( $repository, $token ) {
		list( $owner, $name ) = array_map( 'trim', explode( '/', $repository, 2 ) );
		$response             = ThemisDB_GitHub_Client::request(
			'GET',
			sprintf(
				'https://api.github.com/repos/%s/%s',
				rawurlencode( $owner ),
				rawurlencode( $name )
			),
			array( 'token' => $token )
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if (
			200 !== (int) ( $response['status_code'] ?? 0 )
			|| true !== ( $response['json']['private'] ?? null )
		) {
			return new WP_Error( 'build_repository_not_private', 'Das Build-Repository muss privat sein.' );
		}
		return true;
	}

	private static function fail_dispatch( $job_id, $message ) {
		global $wpdb;
		$wpdb->update(
			TDBF_Database::table_jobs(),
			array(
				'status'     => 'failed',
				'last_error' => sanitize_text_field( $message ),
				'updated_at' => current_time( 'mysql' ),
			),
			array(
				'id'     => $job_id,
				'status' => 'dispatching',
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	private static function rotate_build_token( $job_id ) {
		global $wpdb;
		$token = wp_generate_password( 48, false, false );
		$wpdb->update(
			TDBF_Database::table_jobs(),
			array( 'build_token_hash' => TDBF_Jobs::hash_token( $token ) ),
			array( 'id' => $job_id ),
			array( '%s' ),
			array( '%d' )
		);
		set_transient( 'tdbf_dispatch_token_' . $job_id, $token, HOUR_IN_SECONDS );
		return $token;
	}

	private static function get_job( $job_id ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . TDBF_Database::table_jobs() . ' WHERE id = %d',
				absint( $job_id )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	}
}
