<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDBF_Downloads {
	public static function init() {
		add_filter( 'themisdb_license_portal_artifact_action', array( __CLASS__, 'render_action' ), 10, 2 );
		add_action( 'admin_post_tdbf_download_artifact', array( __CLASS__, 'handle_download' ) );
	}

	public static function render_action( $html, $license ) {
		$license_id = absint( $license['id'] ?? 0 );
		$job        = self::authorized_job( $license_id, get_current_user_id() );
		if ( ! $job ) {
			return (string) $html;
		}

		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'     => 'tdbf_download_artifact',
					'license_id' => $license_id,
				),
				admin_url( 'admin-post.php' )
			),
			'tdbf_download_' . $license_id
		);

		return (string) $html
			. '<a class="button button-primary themisdb-build-download" href="'
			. esc_url( $url )
			. '">'
			. esc_html__( 'Build-Artefakt herunterladen', 'themisdb-build-fulfillment' )
			. '</a> ';
	}

	public static function handle_download() {
		$license_id = isset( $_GET['license_id'] ) ? absint( $_GET['license_id'] ) : 0;
		check_admin_referer( 'tdbf_download_' . $license_id );

		$job = self::authorized_job( $license_id, get_current_user_id() );
		if ( ! $job ) {
			wp_die( esc_html__( 'Build-Artefakt ist nicht verfuegbar.', 'themisdb-build-fulfillment' ), '', array( 'response' => 403 ) );
		}

		$path = self::validated_artifact_path( $job->artifact_path );
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'Build-Artefakt fehlt auf dem Server.', 'themisdb-build-fulfillment' ), '', array( 'response' => 404 ) );
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . TDBF_Database::table_jobs() . ' SET download_count = download_count + 1, last_downloaded_at = %s WHERE id = %d AND status = %s',
				current_time( 'mysql' ),
				(int) $job->id,
				'artifact_ready'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', sanitize_file_name( $job->artifact_filename ) ) . '"' );
		readfile( $path );
		exit;
	}

	public static function authorized_job( $license_id, $user_id ) {
		$license_id = absint( $license_id );
		$user_id    = absint( $user_id );
		if ( $license_id <= 0 || $user_id <= 0 || ! class_exists( 'ThemisDB_License_Manager' ) ) {
			return null;
		}
		$customer_id = absint( get_user_meta( $user_id, 'themisdb_customer_id', true ) );
		if ( $customer_id <= 0 ) {
			return null;
		}

		$license = ThemisDB_License_Manager::get_license( $license_id );
		if (
			! is_array( $license )
			|| 'active' !== ( $license['license_status'] ?? '' )
			|| (int) ( $license['customer_id'] ?? 0 ) !== $customer_id
			|| ( ! empty( $license['expiry_date'] ) && (string) $license['expiry_date'] < wp_date( 'Y-m-d' ) )
		) {
			return null;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$job = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . TDBF_Database::table_jobs() . ' WHERE license_id = %d AND customer_id = %d AND status = %s LIMIT 1',
				$license_id,
				$customer_id,
				'artifact_ready'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return $job ? $job : null;
	}

	public static function validated_artifact_path( $path ) {
		$root        = defined( 'THEMISDB_BUILD_STORAGE_DIR' ) ? wp_normalize_path( trailingslashit( (string) THEMISDB_BUILD_STORAGE_DIR ) ) : '';
		$path        = wp_normalize_path( (string) $path );
		$web_root    = wp_normalize_path( untrailingslashit( ABSPATH ) ) . '/';
		$is_absolute = path_is_absolute( $root ) || (bool) preg_match( '/^[A-Za-z]:\//', $root );
		if (
			'' === $root
			|| ! $is_absolute
			|| 0 === strpos( trailingslashit( $root ), $web_root )
			|| 0 !== strpos( $path, $root )
		) {
			return '';
		}

		$real      = realpath( $path );
		$real_root = realpath( untrailingslashit( $root ) );
		if ( false === $real || false === $real_root || 0 !== strpos( wp_normalize_path( $real ), wp_normalize_path( $real_root ) . '/' ) ) {
			return '';
		}

		return $real;
	}
}
