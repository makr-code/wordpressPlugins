<?php
/*
╔═════════════════════════════════════════════════════════════════════╗
║ ThemisDB - Hybrid Database System                                   ║
╠═════════════════════════════════════════════════════════════════════╣
  File:            class-database.php                                 ║
  Plugin:          themisdb-support-portal                            ║
  Version:         1.0.0                                              ║
╚═════════════════════════════════════════════════════════════════════╝
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Database handler for ThemisDB Support Portal.
 * Creates and manages the tickets and messages tables.
 */
class ThemisDB_Support_Database {

    const DB_VERSION = '1.3.0';

    /**
     * Called on plugins_loaded – runs a schema upgrade if needed.
     */
	public static function init() {
		$installed_version = get_option( 'themisdb_support_db_version', '0' );
		if ( version_compare( $installed_version, self::DB_VERSION, '<' ) ) {
			if ( self::create_tables() ) {
				update_option( 'themisdb_support_db_version', self::DB_VERSION );
			}
		}
	}

    /**
     * Create or update the support portal database tables.
     */
    public static function create_tables() {
        global $wpdb;

        $charset_collate      = $wpdb->get_charset_collate();
        $table_tickets        = $wpdb->prefix . 'themisdb_support_tickets';
        $table_messages       = $wpdb->prefix . 'themisdb_support_messages';
        $table_customer_accounts = $wpdb->prefix . 'themisdb_customer_accounts';
        $table_customer_sessions = $wpdb->prefix . 'themisdb_customer_sessions';

        // Legacy installations may keep a foreign key on benefit_id.
        // dbDelta can fail when changing a constrained column definition.
        self::drop_legacy_benefit_foreign_key($table_tickets);

        $sql = "CREATE TABLE $table_tickets (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_number varchar(20) NOT NULL,
            subject varchar(255) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'open',
            priority varchar(20) NOT NULL DEFAULT 'normal',
            customer_name varchar(255) NOT NULL DEFAULT '',
            customer_email varchar(255) NOT NULL DEFAULT '',
            customer_company varchar(255) DEFAULT NULL,
            license_key varchar(100) DEFAULT NULL,
            benefit_id bigint(20) unsigned DEFAULT NULL,
            customer_account_id bigint(20) unsigned DEFAULT NULL,
            user_id bigint(20) unsigned DEFAULT NULL,
            assignee_user_id bigint(20) unsigned DEFAULT NULL,
            sla_due_at datetime DEFAULT NULL,
            sla_warned_at datetime DEFAULT NULL,
            sla_breached_at datetime DEFAULT NULL,
            ticket_type varchar(20) NOT NULL DEFAULT 'request',
            queue varchar(20) NOT NULL DEFAULT 'triage',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY ticket_number (ticket_number),
            KEY status (status),
            KEY customer_account_id (customer_account_id),
            KEY user_id (user_id),
            KEY assignee_user_id (assignee_user_id),
            KEY benefit_id (benefit_id),
            KEY license_key (license_key)
        ) $charset_collate;

        CREATE TABLE $table_messages (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_id bigint(20) unsigned NOT NULL,
            author_name varchar(255) NOT NULL DEFAULT '',
            author_email varchar(255) NOT NULL DEFAULT '',
            message longtext NOT NULL,
            is_admin_reply tinyint(1) NOT NULL DEFAULT 0,
            is_internal tinyint(1) NOT NULL DEFAULT 0,
            external_ref varchar(191) DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id),
            UNIQUE KEY ticket_external_ref (ticket_id, external_ref)
        ) $charset_collate;";

        $sql .= "\nCREATE TABLE $table_customer_accounts (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            customer_uuid char(36) NOT NULL,
            guest_author_id bigint(20) unsigned DEFAULT NULL,
            primary_license_id bigint(20) unsigned DEFAULT NULL,
            customer_email varchar(190) NOT NULL,
            customer_name varchar(255) NOT NULL DEFAULT '',
            customer_company varchar(255) NOT NULL DEFAULT '',
            support_tier varchar(32) NOT NULL DEFAULT '',
            account_status varchar(20) NOT NULL DEFAULT 'active',
            last_login_at datetime DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY customer_uuid (customer_uuid),
            UNIQUE KEY customer_email (customer_email),
            KEY guest_author_id (guest_author_id),
            KEY primary_license_id (primary_license_id),
            KEY account_status (account_status)
        ) $charset_collate;";

        $sql .= "\nCREATE TABLE $table_customer_sessions (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            customer_account_id bigint(20) unsigned NOT NULL,
            license_id bigint(20) unsigned DEFAULT NULL,
            session_token_hash char(64) NOT NULL,
            session_nonce char(64) NOT NULL,
            expires_at datetime NOT NULL,
            last_seen_at datetime DEFAULT NULL,
            ip_address varchar(64) DEFAULT NULL,
            user_agent varchar(255) DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY session_token_hash (session_token_hash),
            KEY customer_account_id (customer_account_id),
            KEY expires_at (expires_at)
        ) $charset_collate;";

        $table_incident_log = $wpdb->prefix . 'themisdb_incident_log';

        $sql .= "\nCREATE TABLE $table_incident_log (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            domain varchar(50) NOT NULL DEFAULT 'system',
            severity varchar(20) NOT NULL DEFAULT 'medium',
            status varchar(20) NOT NULL DEFAULT 'open',
            last_error varchar(1000) NOT NULL DEFAULT '',
            retry_count int(10) unsigned NOT NULL DEFAULT 0,
            context longtext DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY domain (domain),
            KEY status (status),
            KEY severity (severity)
        ) $charset_collate;";

        $table_mail_log = $wpdb->prefix . 'themisdb_mail_log';

        $sql .= "\nCREATE TABLE $table_mail_log (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_type varchar(50) NOT NULL DEFAULT '',
            recipient varchar(255) NOT NULL DEFAULT '',
            subject varchar(500) NOT NULL DEFAULT '',
            status varchar(10) NOT NULL DEFAULT 'sent',
            error_msg varchar(500) DEFAULT NULL,
            context_json longtext DEFAULT NULL,
            sent_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY event_type (event_type),
            KEY status (status),
            KEY sent_at (sent_at)
        ) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed plugin-owned schema migration.
		$columns    = (array) $wpdb->get_col( "SHOW COLUMNS FROM `$table_messages`" );
		$migrations = array(
			'is_internal'  => 'tinyint(1) NOT NULL DEFAULT 0',
			'external_ref' => 'varchar(191) DEFAULT NULL',
		);
		foreach ( $migrations as $column => $definition ) {
			if ( in_array( $column, $columns, true ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted migration column definitions.
			$result = $wpdb->query( "ALTER TABLE `$table_messages` ADD COLUMN `$column` $definition" );
			if ( false === $result ) {
				return false;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed plugin-owned schema inspection.
		$indexes = (array) $wpdb->get_col( "SHOW INDEX FROM `$table_messages` WHERE Key_name = 'ticket_external_ref'" );
		if ( empty( $indexes ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed unique index migration.
			$result = $wpdb->query( "ALTER TABLE `$table_messages` ADD UNIQUE KEY ticket_external_ref (ticket_id, external_ref)" );
			if ( false === $result ) {
				return false;
			}
		}

		return true;
    }

    /**
     * Drop legacy FK `fk_themisdb_ticket_benefit` if it exists.
     */
    private static function drop_legacy_benefit_foreign_key($table_tickets) {
        global $wpdb;

        $constraint_name = 'fk_themisdb_ticket_benefit';
        $table_schema = defined('DB_NAME') ? DB_NAME : '';
        if ($table_schema === '') {
            return;
        }

        $exists = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT CONSTRAINT_NAME
                 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = %s
                   AND TABLE_NAME = %s
                   AND CONSTRAINT_TYPE = 'FOREIGN KEY'
                   AND CONSTRAINT_NAME = %s
                 LIMIT 1",
                $table_schema,
                $table_tickets,
                $constraint_name
            )
        );

        if (!empty($exists)) {
            $wpdb->query("ALTER TABLE `$table_tickets` DROP FOREIGN KEY `$constraint_name`");
        }
    }

    /**
     * Drop all plugin tables (used by uninstall.php).
     */
    public static function drop_tables() {
        global $wpdb;
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_support_messages");
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_support_tickets");
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_customer_sessions");
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_customer_accounts");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed plugin-owned incident table cleanup.
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_incident_log");
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_mail_log");
    }
}
