<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDEB_Database {
	const DB_VERSION = '1.0.0';

	public static function activate() {
		self::create_tables();
		update_option( 'tdeb_db_version', self::DB_VERSION, false );
	}

	public static function table_subscribers() {
		global $wpdb;
		return $wpdb->prefix . 'themisdb_briefing_subscribers';
	}

	public static function table_campaigns() {
		global $wpdb;
		return $wpdb->prefix . 'themisdb_briefing_campaigns';
	}

	public static function table_deliveries() {
		global $wpdb;
		return $wpdb->prefix . 'themisdb_briefing_deliveries';
	}

	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate = $wpdb->get_charset_collate();
		$subscribers     = self::table_subscribers();
		$campaigns       = self::table_campaigns();
		$deliveries      = self::table_deliveries();

		dbDelta(
			"CREATE TABLE {$subscribers} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				email varchar(255) NOT NULL,
				email_hash char(64) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				categories varchar(100) NOT NULL DEFAULT 'newsletter',
				confirmation_token_hash char(64) NOT NULL DEFAULT '',
				unsubscribe_token_hash char(64) NOT NULL DEFAULT '',
				consent_text text NOT NULL,
				consent_at datetime NOT NULL,
				confirmed_at datetime DEFAULT NULL,
				unsubscribed_at datetime DEFAULT NULL,
				ip_hash char(64) NOT NULL DEFAULT '',
				source varchar(100) NOT NULL DEFAULT 'shortcode',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY email_hash (email_hash)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$campaigns} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				category varchar(32) NOT NULL DEFAULT 'newsletter',
				subject varchar(255) NOT NULL,
				body longtext NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'draft',
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				sent_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY status_category (status,category)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$deliveries} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				campaign_id bigint(20) unsigned NOT NULL,
				subscriber_id bigint(20) unsigned NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				error_message varchar(500) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				sent_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY campaign_subscriber (campaign_id,subscriber_id),
				KEY delivery_status (status,campaign_id)
			) {$charset_collate};"
		);
	}
}
