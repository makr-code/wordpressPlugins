<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ThemisDB_DB_Transfer_Receiver {
	public static function init() {
		ThemisDB_DB_Transfer_Service::init_options();
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			ThemisDB_DB_Transfer_Service::NAMESPACE_ROUTE,
			'/ping',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'ping' ),
				'permission_callback' => array( __CLASS__, 'auth_callback' ),
			)
		);
		register_rest_route(
			ThemisDB_DB_Transfer_Service::NAMESPACE_ROUTE,
			'/transfers',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'begin' ),
				'permission_callback' => array( __CLASS__, 'auth_callback' ),
			)
		);
		register_rest_route(
			ThemisDB_DB_Transfer_Service::NAMESPACE_ROUTE,
			'/transfers/(?P<id>[a-z0-9-]+)/chunks/(?P<chunk>\d+)',
			array(
				'methods'             => 'PUT',
				'callback'            => array( __CLASS__, 'upload_chunk' ),
				'permission_callback' => array( __CLASS__, 'auth_callback' ),
			)
		);
		register_rest_route(
			ThemisDB_DB_Transfer_Service::NAMESPACE_ROUTE,
			'/transfers/(?P<id>[a-z0-9-]+)/verify',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'verify' ),
				'permission_callback' => array( __CLASS__, 'auth_callback' ),
			)
		);
		register_rest_route(
			ThemisDB_DB_Transfer_Service::NAMESPACE_ROUTE,
			'/transfers/(?P<id>[a-z0-9-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( __CLASS__, 'auth_callback' ),
			)
		);
	}

	public static function auth_callback( WP_REST_Request $request ) {
	    if (is_multisite()) {
	        return new WP_Error('transfer_multisite_disabled', 'Transfer-Receiver ist im Multisite-MVP deaktiviert.', array('status' => 403));
	    }

		if ( '1' !== (string) get_option( 'themisdb_db_backup_receiver_enabled', '0' ) ) {
			return new WP_Error( 'transfer_receiver_disabled', 'Transfer-Empfaenger ist deaktiviert.', array( 'status' => 403 ) );
		}
		$secret = (string) get_option('themisdb_db_backup_receiver_secret', '');
		if (!ThemisDB_DB_Transfer_Service::valid_secret($secret)) {
			return new WP_Error('transfer_secret_weak', 'Receiver-Secret ist zu schwach.', array('status' => 503));
		}

		return ThemisDB_DB_Transfer_Service::verify_request(
			$request,
			$secret,
			(string) get_option( 'themisdb_db_backup_receiver_source', '' )
		);
	}

	public static function ping() {
		return rest_ensure_response(
			array(
				'ok'              => true,
				'plugin_version'  => THEMISDB_DB_BACKUP_VERSION,
				'wp_version'      => get_bloginfo( 'version' ),
				'php_version'     => PHP_VERSION,
				'source_expected' => (string) get_option( 'themisdb_db_backup_receiver_source', '' ),
				'capabilities'    => array( 'db', 'chunked-upload', 'dry-run' ),
			)
		);
	}

	public static function begin( WP_REST_Request $request ) {
		$storage = ThemisDB_DB_Transfer_Service::validate_transfer_storage();
		if (is_wp_error($storage)) {
		    return $storage;
		}

		$payload = json_decode( (string) $request->get_body(), true );
		$id      = sanitize_key( (string) ( $payload['transfer_id'] ?? '' ) );
		$sha     = strtolower( sanitize_text_field( (string) ( $payload['sha256'] ?? '' ) ) );
		$size    = absint( $payload['size'] ?? 0 );
		$chunks  = absint( $payload['chunks'] ?? 0 );

		$max_bytes = (int) apply_filters('themisdb_db_transfer_max_bytes', ThemisDB_DB_Transfer_Restore::DEFAULT_MAX_BYTES);
		if (
			'' === $id
			|| !preg_match('/^[a-f0-9]{64}$/', $sha)
			|| $size <= 0
			|| $size > $max_bytes
			|| $chunks <= 0
			|| $chunks > 100000
			|| $chunks !== (int) ceil($size / ThemisDB_DB_Transfer_Service::CHUNK_SIZE)
		) {
			return new WP_Error( 'invalid_transfer_manifest', 'Transfer-Manifest ist ungueltig.', array( 'status' => 422 ) );
		}
		$free = @disk_free_space(ThemisDB_DB_Transfer_Service::get_transfer_dir());
		if (false !== $free && (int) $free < $size * 2) {
			return new WP_Error('transfer_storage_full', 'Nicht genug freier Speicherplatz fuer Paket und Chunks.', array('status' => 507));
		}
		if ( ThemisDB_DB_Transfer_Service::job( $id ) ) {
			return new WP_Error( 'transfer_exists', 'Transfer-ID ist bereits vorhanden.', array( 'status' => 409 ) );
		}

		$job = array(
			'id'              => $id,
			'status'          => 'uploading',
			'created_at'      => current_time( 'mysql' ),
			'updated_at'      => current_time( 'mysql' ),
			'sha256'          => $sha,
			'size'            => $size,
			'chunks'          => $chunks,
			'received_chunks' => array(),
			'source'          => array(
				'site_url'       => esc_url_raw( (string) ( $payload['site_url'] ?? '' ) ),
				'home_url'       => esc_url_raw( (string) ( $payload['home_url'] ?? '' ) ),
				'wp_version'     => sanitize_text_field( (string) ( $payload['wp_version'] ?? '' ) ),
				'plugin_version' => sanitize_text_field( (string) ( $payload['plugin_version'] ?? '' ) ),
				'table_prefix'   => sanitize_key( (string) ( $payload['table_prefix'] ?? '' ) ),
			),
		);
		$dir = trailingslashit( ThemisDB_DB_Transfer_Service::get_transfer_dir() ) . $id;
		wp_mkdir_p( $dir );
		ThemisDB_DB_Transfer_Service::protect_directory( $dir );
		ThemisDB_DB_Transfer_Service::save_job( $job );

		return rest_ensure_response(
			array(
				'ok'          => true,
				'transfer_id' => $id,
				'status'      => 'uploading',
			)
		);
	}

	public static function upload_chunk( WP_REST_Request $request ) {
		$id    = sanitize_key( (string) $request->get_param( 'id' ) );
		$chunk = absint( $request->get_param( 'chunk' ) );
		$job   = ThemisDB_DB_Transfer_Service::job( $id );
		if ( ! $job || 'uploading' !== $job['status'] || $chunk >= (int) $job['chunks'] ) {
			return new WP_Error( 'transfer_chunk_invalid', 'Transfer oder Chunk ist ungueltig.', array( 'status' => 409 ) );
		}

		$body     = (string) $request->get_body();
		$expected = sanitize_text_field( (string) $request->get_header( 'X-ThemisDB-Chunk-SHA256' ) );
		$offset = $chunk * ThemisDB_DB_Transfer_Service::CHUNK_SIZE;
		$expected_size = min(
			ThemisDB_DB_Transfer_Service::CHUNK_SIZE,
			(int) $job['size'] - $offset
		);
		if ( $expected_size <= 0 || strlen( $body ) !== $expected_size ) {
			return new WP_Error( 'transfer_chunk_size', 'Chunk-Groesse entspricht nicht dem Transfer-Manifest.', array( 'status' => 422 ) );
		}
		if ( '' === $body || ! preg_match( '/^[a-f0-9]{64}$/', $expected ) || ! hash_equals( $expected, hash( 'sha256', $body ) ) ) {
			return new WP_Error( 'transfer_chunk_hash', 'Chunk-Hash stimmt nicht.', array( 'status' => 422 ) );
		}

		$dir = trailingslashit( ThemisDB_DB_Transfer_Service::get_transfer_dir() ) . $id;
		wp_mkdir_p( $dir );
		$chunk_path = $dir . '/' . str_pad( (string) $chunk, 8, '0', STR_PAD_LEFT ) . '.part';
		if ( false === file_put_contents( $chunk_path, $body, LOCK_EX ) ) {
			return new WP_Error( 'transfer_chunk_write', 'Chunk konnte nicht gespeichert werden.', array( 'status' => 500 ) );
		}

		$job['received_chunks'][ (string) $chunk ] = array(
			'sha256' => $expected,
			'size'   => strlen( $body ),
		);
		ksort( $job['received_chunks'], SORT_NUMERIC );
		$job['updated_at'] = current_time( 'mysql' );
		ThemisDB_DB_Transfer_Service::save_job( $job );

		return rest_ensure_response(
			array(
				'ok'       => true,
				'received' => count( $job['received_chunks'] ),
				'total'    => (int) $job['chunks'],
			)
		);
	}

	public static function verify( WP_REST_Request $request ) {
		$id  = sanitize_key( (string) $request->get_param( 'id' ) );
		$job = ThemisDB_DB_Transfer_Service::job( $id );
		if ( ! $job ) {
			return new WP_Error( 'transfer_not_found', 'Transfer nicht gefunden.', array( 'status' => 404 ) );
		}

		if ( count( $job['received_chunks'] ) !== (int) $job['chunks'] ) {
			return new WP_Error( 'transfer_incomplete', 'Noch nicht alle Chunks vorhanden.', array( 'status' => 409 ) );
		}

		$zip = ThemisDB_DB_Transfer_Service::package_path( $id );
		$dir = trailingslashit( ThemisDB_DB_Transfer_Service::get_transfer_dir() ) . $id;
		$fh  = fopen( $zip, 'wb' );
		if ( ! $fh ) {
			return new WP_Error( 'transfer_merge_failed', 'Transfer-Datei konnte nicht erstellt werden.', array( 'status' => 500 ) );
		}
		for ( $i = 0; $i < (int) $job['chunks']; $i++ ) {
			$part = $dir . '/' . str_pad( (string) $i, 8, '0', STR_PAD_LEFT ) . '.part';
			if ( ! is_file( $part ) ) {
				fclose( $fh );
				return new WP_Error( 'transfer_chunk_missing', 'Ein Chunk fehlt.', array( 'status' => 409 ) );
			}
			$chunk = fopen( $part, 'rb' );
			stream_copy_to_stream( $chunk, $fh );
			fclose( $chunk );
		}
		fclose( $fh );

		if ( (int) filesize( $zip ) !== (int) $job['size'] || ! hash_equals( $job['sha256'], hash_file( 'sha256', $zip ) ) ) {
			@unlink( $zip );
			return new WP_Error( 'transfer_package_hash', 'Paket-Hash oder Groesse stimmt nicht.', array( 'status' => 422 ) );
		}

		$validation = self::validate_zip( $zip, $job );
		if ( is_wp_error( $validation ) ) {
			$job['status'] = 'failed';
			$job['error']  = $validation->get_error_message();
			ThemisDB_DB_Transfer_Service::save_job( $job );
			return $validation;
		}

		$job['status']      = 'verified';
		$job['verified_at'] = current_time( 'mysql' );
		$job['updated_at']  = current_time( 'mysql' );
		$job['manifest'] = $validation;
		ThemisDB_DB_Transfer_Service::save_job( $job );

		return rest_ensure_response(
			array(
				'ok'          => true,
				'transfer_id' => $id,
				'status'      => 'verified',
				'manifest'    => $validation,
			)
		);
	}

	public static function status( WP_REST_Request $request ) {
		$job = ThemisDB_DB_Transfer_Service::job( sanitize_key( (string) $request->get_param( 'id' ) ) );
		if ( ! $job ) {
			return new WP_Error( 'transfer_not_found', 'Transfer nicht gefunden.', array( 'status' => 404 ) );
		}
		return rest_ensure_response( $job );
	}

	private static function validate_zip( $zip_path, $job ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_missing', 'ZipArchive fehlt.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'zip_invalid', 'ZIP ist ungueltig.' );
		}
		$allowed = array( 'backup-meta.json' => true, 'dump.sql' => true );
		$entries = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( false === $name || ! isset( $allowed[ $name ] ) ) {
				$zip->close();
				return new WP_Error( 'zip_entry_blocked', 'Transfer-ZIP enthaelt unerlaubte Dateien.' );
			}
			$entries[ $name ] = $zip->statIndex( $i );
		}
		$meta_raw = $zip->getFromName( 'backup-meta.json' );
		$dump_size = $entries['dump.sql'] ?? false;
		$meta_size = $entries['backup-meta.json'] ?? false;
		$zip->close();
		$meta = json_decode( (string) $meta_raw, true );
		if (
			2 !== count( $entries ) ||
			false === $dump_size ||
			false === $meta_size ||
			(int) $meta_size['size'] > 1024 * 1024 ||
			(int) $dump_size['size'] > ThemisDB_DB_Transfer_Restore::DEFAULT_MAX_DUMP_BYTES ||
			! is_array( $meta ) ||
			empty( $meta['transfer_safe'] ) ||
			empty( $dump_size['size'] )
		) {
			return new WP_Error( 'package_not_transfer_safe', 'Paket ist kein transfer-sicherer Snapshot.' );
		}
		$source_prefix = (string) ( $meta['table_prefix'] ?? '' );
		if ( '' === $source_prefix || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', $source_prefix ) ) {
			return new WP_Error( 'prefix_invalid', 'Source-Tabellenpraefix ist ungueltig.' );
		}
		$tables = isset($meta['tables']) && is_array($meta['tables']) ? array_values(array_map('strval', $meta['tables'])) : array();
		if (empty($tables)) {
			return new WP_Error('table_manifest_missing', 'Transfer-Tabellenmanifest fehlt.');
		}
		$valid_sql = ThemisDB_DB_Transfer_Restore::validate_sql_dump($zip_path, $meta);
		if (is_wp_error($valid_sql)) {
			return $valid_sql;
		}
		return $meta;
	}
}
