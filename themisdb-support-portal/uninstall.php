<?php
/*
╔═════════════════════════════════════════════════════════════════════╗
║ ThemisDB - Hybrid Database System                                   ║
╠═════════════════════════════════════════════════════════════════════╣
  File:            uninstall.php                                      ║
  Plugin:          themisdb-support-portal                            ║
╚═════════════════════════════════════════════════════════════════════╝
 */

// Prevent direct access
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Drop plugin tables
global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_support_messages");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_support_tickets");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_customer_sessions");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_customer_accounts");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_incident_log");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}themisdb_mail_log");

wp_clear_scheduled_hook('themisdb_support_customer_session_gc');
wp_clear_scheduled_hook('themisdb_sla_check');
wp_clear_scheduled_hook('themisdb_license_recovery_expire');

// Delete plugin options
delete_option('themisdb_support_redirect_url');
delete_option('themisdb_support_email_notifications');
delete_option('themisdb_support_status_email_notifications');
delete_option('themisdb_support_assignee_email_notifications');
delete_option('themisdb_support_email_from');
delete_option('themisdb_support_email_from_name');
delete_option('themisdb_support_admin_email');
delete_option('themisdb_support_default_assignee_user_id');
delete_option('themisdb_support_customer_auth_mode');
delete_option('themisdb_support_customer_profile_sync_enabled');
delete_option('themisdb_support_db_version');
delete_option('themisdb_support_management_email');
delete_option('themisdb_sla_last_management_alert');
