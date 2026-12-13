<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDBF_Jobs {
	public static function init() {
		add_action( 'themisdb_license_activated', array( __CLASS__, 'enqueue_for_license' ), 10, 2 );
	}

	public static function enqueue_for_license( $license_id, $license = null ) {
		global $wpdb;

		$license_id = absint( $license_id );
		if ( $license_id <= 0 ) {
			return new WP_Error( 'invalid_license', 'Ungültige Lizenz.' );
		}

		$table = TDBF_Database::table_jobs();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is fixed by the plugin prefix.
		$existing = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE license_id = %d", $license_id )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $existing > 0 ) {
			return $existing;
		}

		if ( ! is_array( $license ) && class_exists( 'ThemisDB_License_Manager' ) ) {
			$license = ThemisDB_License_Manager::get_license( $license_id );
		}
		if (
			! is_array( $license )
			|| 'active' !== ( $license['license_status'] ?? '' )
			|| empty( $license['order_id'] )
			|| empty( $license['customer_id'] )
		) {
			return new WP_Error( 'ineligible_license', 'Lizenz ist nicht für einen Build berechtigt.' );
		}

		$order = class_exists( 'ThemisDB_Order_Manager' )
			? ThemisDB_Order_Manager::get_order( (int) $license['order_id'] )
			: null;
		if (
			! is_array( $order )
			|| ! in_array( $order['status'], array( 'confirmed', 'signed', 'active' ), true )
			|| (int) ( $order['customer_id'] ?? 0 ) !== (int) $license['customer_id']
		) {
			return new WP_Error( 'order_not_confirmed', 'Bestellung ist nicht bestätigt oder gehört nicht zur Lizenz.' );
		}

		$correlation_id = wp_generate_uuid4();
		$build_token    = wp_generate_password( 48, false, false );
		$manifest       = array(
			'build_id'        => $correlation_id,
			'license_id'      => $license_id,
			'order_id'        => (int) $license['order_id'],
			'product_edition' => sanitize_text_field( $license['product_edition'] ?? '' ),
			'entitlements'    => array(
				'max_nodes'      => (int) ( $license['max_nodes'] ?? 0 ),
				'max_cores'      => (int) ( $license['max_cores'] ?? 0 ),
				'max_storage_gb' => (int) ( $license['max_storage_gb'] ?? 0 ),
			),
		);
		$manifest_json  = wp_json_encode( $manifest );
		if ( false === $manifest_json ) {
			return new WP_Error( 'manifest_encode_failed', 'Build-Manifest konnte nicht erzeugt werden.' );
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'correlation_id'     => $correlation_id,
				'order_id'           => (int) $license['order_id'],
				'license_id'         => $license_id,
				'customer_id'        => (int) $license['customer_id'],
				'product_edition'    => sanitize_text_field( $license['product_edition'] ?? '' ),
				'build_request_json' => $manifest_json,
				'build_token_hash'   => self::hash_token( $build_token ),
				'status'             => 'pending_dispatch',
				'created_at'         => current_time( 'mysql' ),
				'updated_at'         => current_time( 'mysql' ),
			),
			array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( 1 !== (int) $inserted ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is fixed by the plugin prefix.
			$existing = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM {$table} WHERE license_id = %d", $license_id )
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $existing > 0 ? $existing : new WP_Error( 'job_insert_failed', 'Build-Auftrag konnte nicht gespeichert werden.' );
		}

		$job_id = (int) $wpdb->insert_id;
		set_transient( 'tdbf_dispatch_token_' . $job_id, $build_token, HOUR_IN_SECONDS );
		return $job_id;
	}

	public static function hash_token( $token ) {
		$salt = defined( 'AUTH_SALT' ) ? AUTH_SALT : wp_salt( 'auth' );
		return hash_hmac( 'sha256', (string) $token, $salt );
	}
}
