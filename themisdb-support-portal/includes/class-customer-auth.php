<?php

if (!defined('ABSPATH')) {
    exit;
}

class ThemisDB_Support_Customer_Auth {

	public static function authenticate_with_license_file( $file_content ) {
		$data = json_decode( (string) $file_content, true );

		if ( ! is_array( $data ) || ! isset( $data['license_key'] ) || ! is_string( $data['license_key'] ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Ungültiges Lizenzdatei-Format', 'themisdb-support-portal' ),
			);
		}

		if ( ! self::validate_license_key_format( (string) $data['license_key'] ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Ungültiger Lizenzschlüssel', 'themisdb-support-portal' ),
			);
		}

		$license = self::verify_license_signature( $data );
		if ( ! $license ) {
			return array(
				'success' => false,
				'error'   => __( 'Lizenzsignatur ist ungültig', 'themisdb-support-portal' ),
			);
		}

		$customer       = self::valid_license_customer( (int) $license['id'] );
		$customer_email = isset( $data['customer_email'] ) && is_string( $data['customer_email'] )
			? sanitize_email( $data['customer_email'] )
			: '';
		if ( ! $customer || ! $customer_email || 0 !== strcasecmp( $customer_email, $customer['customer_email'] ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Lizenz oder Kundenzuordnung ist ungültig', 'themisdb-support-portal' ),
			);
		}

		$payload = array(
			'customer_email'    => $customer['customer_email'],
			'customer_name'     => $customer['customer_name'],
			'customer_company'  => $customer['customer_company'],
			'support_tier'      => $customer['product_edition'],
			'primary_license_id' => (int) $license['id'],
		);

		$account = ThemisDB_Support_Customer_Account_Repository::create_or_update_from_license( $payload );
		if ( ! $account || 'active' !== $account['account_status'] ) {
			return array(
				'success' => false,
				'error'   => __( 'Kundenkonto konnte nicht angelegt werden', 'themisdb-support-portal' ),
			);
		}

		$session = ThemisDB_Support_Customer_Session_Manager::create_session( (int) $account['id'], (int) $license['id'] );
		if ( ! $session ) {
			return array(
				'success' => false,
				'error'   => __( 'Kundensitzung konnte nicht erstellt werden', 'themisdb-support-portal' ),
			);
		}

		ThemisDB_Support_Customer_Account_Repository::touch_last_login( (int) $account['id'] );

		return array(
			'success'             => true,
			'customer_account_id' => (int) $account['id'],
			'session_id'          => (int) $session['id'],
		);
	}

    public static function logout_customer() {
        return ThemisDB_Support_Customer_Session_Manager::destroy_session();
    }

	/**
	 * Resolve an active license and its customer exclusively from stored order data.
	 *
	 * @param int $license_id License row primary key.
	 * @return array|null Active license and customer data.
	 */
	public static function valid_license_customer( $license_id ) {
		global $wpdb;

		$license_id = absint( $license_id );
		if ( ! $license_id ) {
			return null;
		}
		$licenses = $wpdb->prefix . 'themisdb_licenses';
		$orders   = $wpdb->prefix . 'themisdb_orders';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed internal table names.
				"SELECT l.id, l.license_key, l.license_status, l.expiry_date, l.product_edition, o.customer_email, o.customer_name, o.customer_company FROM `$licenses` l INNER JOIN `$orders` o ON o.id = l.order_id WHERE l.id = %d LIMIT 1",
				$license_id
			),
			ARRAY_A
		);
		if ( ! $row || 'active' !== $row['license_status'] || empty( $row['customer_email'] ) ) {
			return null;
		}
		if ( ! empty( $row['expiry_date'] ) ) {
			$expiry = strtotime( (string) $row['expiry_date'] );
			if ( false === $expiry || $expiry < time() ) {
				return null;
			}
		}
		return $row;
	}

    private static function validate_license_key_format($license_key) {
        if (!is_string($license_key) || strpos($license_key, 'THEMIS-') !== 0) {
            return false;
        }

        $parts = explode('-', $license_key);
        if (4 !== count($parts)) {
            return false;
        }

        $valid_tiers = array('COM', 'ENT', 'HYP', 'RES');
        if (!in_array($parts[1], $valid_tiers, true)) {
            return false;
        }

        return 8 === strlen($parts[2]) && 8 === strlen($parts[3]);
    }

    private static function verify_license_signature(array $license_data) {
        global $wpdb;

		if ( empty( $license_data['license_key'] ) || empty( $license_data['signature'] ) || ! is_string( $license_data['signature'] ) ) {
            return false;
        }

        $license_key = (string) $license_data['license_key'];
        $table = $wpdb->prefix . 'themisdb_licenses';

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return false;
        }

        $license = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM `$table` WHERE license_key = %s", $license_key),
            ARRAY_A
        );

        if (!$license) {
            return false;
        }

        $data_to_sign = $license['license_key'] . $license['product_edition'] . $license['customer_id'] . $license['created_at'];
        $expected = hash_hmac('sha256', $data_to_sign, wp_salt('auth'));

        return hash_equals($expected, $license_data['signature']) ? $license : false;
    }
}