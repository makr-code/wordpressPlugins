<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ThemisDB_DB_Transfer_Service {
	const NAMESPACE_ROUTE = 'themisdb-backup/v1';
	const CHUNK_SIZE      = 2097152;

	private static function option_names() {
		return array(
			'themisdb_db_backup_receiver_enabled',
			'themisdb_db_backup_receiver_secret',
			'themisdb_db_backup_receiver_source',
			'themisdb_db_backup_remote_url',
			'themisdb_db_backup_remote_secret',
			'themisdb_db_backup_push_job',
		);
	}

	public static function init_options() {
		foreach ( self::option_names() as $option ) {
			if ( false === get_option( $option, false ) ) {
				add_option( $option, strpos( $option, 'enabled' ) !== false ? 0 : '', '', 'no' );
			}
		}
	}

	public static function get_transfer_dir() {
		$configured = defined( 'THEMISDB_DB_BACKUP_TRANSFER_DIR' )
		    ? wp_normalize_path( (string) THEMISDB_DB_BACKUP_TRANSFER_DIR )
		    : '';
		if ( '' !== $configured ) {
		    return untrailingslashit( $configured );
		}
		return trailingslashit(ThemisDB_DB_Backup_Service::get_storage_dir()) . 'transfers';
	}

	public static function ensure_transfer_dir() {
		$dir = self::get_transfer_dir();
		wp_mkdir_p( $dir );
		self::protect_directory( $dir );
		return $dir;
	}

	public static function validate_transfer_storage() {
		$dir = wp_normalize_path(self::get_transfer_dir());
		$web_root_real = wp_normalize_path((string) realpath(ABSPATH));
		$web_root = $web_root_real . '/';
		$is_absolute = path_is_absolute($dir) || (bool) preg_match('/^[A-Za-z]:\//', $dir);
		if ('' === $dir || !$is_absolute) {
		    return new WP_Error('transfer_storage_invalid', 'Transfer-Verzeichnis muss absolut sein.');
		}
		if (!is_dir($dir) && !wp_mkdir_p($dir)) {
		    return new WP_Error('transfer_storage_create_failed', 'Transfer-Verzeichnis konnte nicht erstellt werden.');
		}
		$real_dir = wp_normalize_path((string) realpath($dir));
		$is_below_web_root = $real_dir !== '' && 0 === strpos(trailingslashit($real_dir), $web_root);
		if ('production' === wp_get_environment_type() && $is_below_web_root) {
		    return new WP_Error('transfer_storage_public', 'Produktions-Transfers muessen ausserhalb des WordPress-Webroots liegen.');
		}
		return true;
	}

	public static function create_transfer_snapshot() {
		$storage = self::validate_transfer_storage();
		if (is_wp_error($storage)) {
		    return $storage;
		}
		self::ensure_transfer_dir();
		return ThemisDB_DB_Backup_Service::create_backup(
		    'transfer',
		    true,
		    true,
		    self::get_transfer_dir(),
		    false
		);
	}

	public static function package_path( $id ) {
		return trailingslashit( self::get_transfer_dir() ) . sanitize_file_name( $id ) . '.zip';
	}

	public static function job( $id ) {
		$id   = sanitize_key( $id );
		$path = trailingslashit( self::get_transfer_dir() ) . $id . '.json';
		if ( ! is_file( $path ) ) {
			return null;
		}
		$job = json_decode( (string) file_get_contents( $path ), true );
		return is_array( $job ) ? $job : null;
	}

	public static function save_job( $job ) {
		$id = sanitize_key( (string) ( $job['id'] ?? '' ) );
		if ( '' === $id ) {
			return false;
		}
		self::ensure_transfer_dir();
		$path = trailingslashit( self::get_transfer_dir() ) . $id . '.json';
		return false !== file_put_contents( $path, wp_json_encode( $job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), LOCK_EX );
	}

	public static function sign( $secret, $timestamp, $body ) {
		return 'sha256=' . hash_hmac( 'sha256', (string) $timestamp . '.' . (string) $body, (string) $secret );
	}

	public static function verify_request( WP_REST_Request $request, $secret, $source_url = '' ) {
		$timestamp = absint( $request->get_header( 'X-ThemisDB-Timestamp' ) );
		$signature = sanitize_text_field( (string) $request->get_header( 'X-ThemisDB-Signature' ) );
		$origin    = untrailingslashit( esc_url_raw( (string) $request->get_header( 'X-ThemisDB-Source' ) ) );
		$body      = (string) $request->get_body();

		if (
			0 === $timestamp
			|| abs( time() - $timestamp ) > 5 * MINUTE_IN_SECONDS
			|| '' === $secret
			|| ! hash_equals( self::sign( $secret, $timestamp, $body ), $signature )
		) {
			return new WP_Error( 'transfer_auth_failed', 'Transfer-Signatur ungueltig.', array( 'status' => 401 ) );
		}

		if ( '' !== $source_url && ! hash_equals( untrailingslashit( esc_url_raw( $source_url ) ), $origin ) ) {
			return new WP_Error( 'transfer_source_mismatch', 'Transfer-Quelle ist nicht freigegeben.', array( 'status' => 403 ) );
		}

		$replay_key = 'tdbt_nonce_' . md5(
			(string) $request->get_method() . '|' .
			(string) $request->get_route() . '|' .
			$timestamp . '|' .
			$signature
		);
		if ( false !== get_transient( $replay_key ) ) {
			return new WP_Error( 'transfer_replay', 'Transfer-Anfrage wurde bereits verarbeitet.', array( 'status' => 409 ) );
		}
		set_transient( $replay_key, 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	public static function secret_headers( $secret, $source, $body ) {
		$timestamp = time();
		return array(
			'X-ThemisDB-Timestamp'       => (string) $timestamp,
			'X-ThemisDB-Signature'       => self::sign( $secret, $timestamp, $body ),
			'X-ThemisDB-Source'          => untrailingslashit( site_url( '/' ) ),
			'X-ThemisDB-Transfer-Source' => sanitize_text_field( (string) $source ),
		);
	}

	public static function protect_directory( $dir ) {
		if ( ! is_file( trailingslashit( $dir ) . '.htaccess' ) ) {
			file_put_contents( trailingslashit( $dir ) . '.htaccess', "Require all denied\n", LOCK_EX );
		}
		if ( ! is_file( trailingslashit( $dir ) . 'index.html' ) ) {
			file_put_contents( trailingslashit( $dir ) . 'index.html', '', LOCK_EX );
		}
	}

	public static function preserve_option( $name ) {
		$name = sanitize_key( (string) $name );
		if ( '' === $name ) {
			return false;
		}

		$exact = array_merge(
			self::option_names(),
			array(
				'siteurl',
				'home',
				'admin_email',
				'active_plugins',
				'stylesheet',
				'template',
				'cron',
				'rewrite_rules',
				'upload_path',
				'upload_url_path',
				'wp_user_roles',
			)
		);
		if ( in_array( $name, $exact, true ) ) {
			return true;
		}

		$patterns = array(
			'tdbt_push_lock_',
			'secret',
			'token',
			'password',
			'credential',
			'api_key',
			'apikey',
			'license_key',
			'licence_key',
			'smtp',
			'github_bridge',
			'stripe',
			'paypal',
			'worldline',
			'wero',
			'epserver',
		);
		foreach ( $patterns as $pattern ) {
			if ( false !== strpos( $name, $pattern ) ) {
				return true;
			}
		}
		return false;
	}

	public static function valid_secret($secret) {
		return is_string($secret) && strlen($secret) >= 32 && preg_match('/[A-Za-z]/', $secret) && preg_match('/[0-9]/', $secret);
	}
}
