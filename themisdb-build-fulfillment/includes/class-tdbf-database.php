<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDBF_Database {
	const DB_VERSION = '1.0.1';

	public static function activate() {
		self::create_tables();
		update_option( 'tdbf_db_version', self::DB_VERSION, false );
	}

	public static function maybe_upgrade() {
		if ( version_compare( (string) get_option( 'tdbf_db_version', '0' ), self::DB_VERSION, '<' ) ) {
			self::activate();
		}
	}

	public static function table_jobs() {
		global $wpdb;
		return $wpdb->prefix . 'themisdb_build_jobs';
	}

	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_jobs();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				correlation_id char(36) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				license_id bigint(20) unsigned NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				product_edition varchar(50) NOT NULL,
				build_request_json longtext NOT NULL,
				build_token_hash char(64) NOT NULL,
				attempt_id char(36) NOT NULL DEFAULT '',
				attempt_started_at datetime DEFAULT NULL,
				lease_expires_at datetime DEFAULT NULL,
				manifest_accessed_at datetime DEFAULT NULL,
				manifest_access_count int(10) unsigned NOT NULL DEFAULT 0,
				status varchar(32) NOT NULL DEFAULT 'pending_dispatch',
				github_repository varchar(190) NOT NULL DEFAULT '',
				github_workflow varchar(190) NOT NULL DEFAULT '',
				github_ref varchar(190) NOT NULL DEFAULT '',
				github_run_id bigint(20) unsigned DEFAULT NULL,
				github_run_url varchar(500) NOT NULL DEFAULT '',
				artifact_url varchar(2000) NOT NULL DEFAULT '',
				artifact_filename varchar(255) NOT NULL DEFAULT '',
				artifact_path varchar(2000) NOT NULL DEFAULT '',
				artifact_sha256 char(64) NOT NULL DEFAULT '',
				artifact_size bigint(20) unsigned NOT NULL DEFAULT 0,
				download_count int(10) unsigned NOT NULL DEFAULT 0,
				last_downloaded_at datetime DEFAULT NULL,
				attempts int(10) unsigned NOT NULL DEFAULT 0,
				last_error varchar(1000) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				dispatched_at datetime DEFAULT NULL,
				completed_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY correlation_id (correlation_id),
				UNIQUE KEY license_id (license_id),
				KEY status_created (status,created_at),
				KEY order_id (order_id)
			) {$wpdb->get_charset_collate()};"
		);
	}
}
