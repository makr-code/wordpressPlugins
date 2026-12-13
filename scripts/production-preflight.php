<?php
/**
 * Validate a configured WordPress target before production deployment.
 *
 * Usage:
 *   php scripts/production-preflight.php /var/www/wordpress/wp-load.php
 */
if (PHP_SAPI !== 'cli' || empty($argv[1])) {
    fwrite(STDERR, "Usage: php scripts/production-preflight.php /path/to/wp-load.php\n");
    exit(2);
}

$wp_load = realpath($argv[1]);
if ($wp_load === false || !is_file($wp_load)) {
    fwrite(STDERR, "wp-load.php was not found: {$argv[1]}\n");
    exit(2);
}

require $wp_load;
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$checks = array();
$check = static function ($ok, $label, $message, $blocking = true) use (&$checks) {
    $checks[] = array(
        'ok' => (bool) $ok,
        'blocking' => (bool) $blocking,
        'label' => $label,
        'message' => $message,
    );
};
$env_flag = static function ($name) {
    return getenv($name) === '1';
};

$home_url = home_url('/');
$site_url = site_url('/');
$check(
    wp_parse_url($home_url, PHP_URL_SCHEME) === 'https' && wp_parse_url($site_url, PHP_URL_SCHEME) === 'https',
    'HTTPS',
    'Home- und Site-URL müssen HTTPS verwenden.'
);
$check(
    function_exists('wp_get_environment_type') && wp_get_environment_type() === 'production',
    'WordPress environment',
    'WP_ENVIRONMENT_TYPE muss production sein.'
);
$check(!defined('WP_DEBUG') || !WP_DEBUG, 'WP_DEBUG', 'WP_DEBUG muss in Produktion deaktiviert sein.');
$check(!defined('WP_DEBUG_DISPLAY') || !WP_DEBUG_DISPLAY, 'Debug display', 'WP_DEBUG_DISPLAY darf nicht aktiv sein.');
$check(defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT, 'File editing', 'DISALLOW_FILE_EDIT muss true sein.');
$check(defined('FORCE_SSL_ADMIN') && FORCE_SSL_ADMIN, 'Admin SSL', 'FORCE_SSL_ADMIN muss true sein.');

$required_plugins = array(
    'themisdb-order-request/themisdb-order-request.php',
    'themisdb-support-portal/themisdb-support-portal.php',
    'themisdb-github-bridge/themisdb-github-bridge.php',
    'themisdb-db-backup/themisdb-db-backup.php',
    'themisdb-email-briefings/themisdb-email-briefings.php',
    'themisdb-build-fulfillment/themisdb-build-fulfillment.php',
);
foreach ($required_plugins as $plugin) {
    $active = is_plugin_active($plugin);
    if (is_multisite()) {
        $active = $active || is_plugin_active_for_network($plugin);
    }
    $check($active, 'Plugin ' . $plugin, 'Pflichtplugin ist nicht aktiv.');
}

$bridge_enabled = get_option('themisdb_github_bridge_enabled', '0') === '1';
$repository = trim((string) get_option('themisdb_github_bridge_repository', ''));
$token = trim((string) get_option('themisdb_github_bridge_token', ''));
$check($bridge_enabled, 'GitHub Bridge', 'Bridge ist nicht aktiviert.');
$check((bool) preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repository), 'GitHub repository', 'owner/repo fehlt oder ist ungültig.');
$check($token !== '', 'GitHub token', 'GitHub-Token ist nicht konfiguriert.');
$check((bool) wp_next_scheduled('themisdb_github_bridge_sync_links'), 'GitHub cron', 'Stündlicher Bridge-Sync ist nicht geplant.');
$build_settings = class_exists('TDBF_Dispatcher') ? TDBF_Dispatcher::settings() : array();
$build_repository = trim((string) ($build_settings['repository'] ?? get_option('tdbf_github_repository', $repository)));
$build_workflow = trim((string) ($build_settings['workflow'] ?? get_option('tdbf_github_workflow', 'build-licensed-release.yml')));
$build_ref = trim((string) ($build_settings['ref'] ?? get_option('tdbf_github_ref', 'main')));
$check(
    (bool) preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $build_repository),
    'Build repository',
    'Build-Repository fehlt oder ist ungültig.'
);
$check($build_workflow !== '', 'Build workflow', 'GitHub Actions Build-Workflow fehlt.');
$check($build_ref !== '', 'Build ref', 'GitHub Build-Ref fehlt.');
$check(
    defined('THEMISDB_BUILD_CALLBACK_SECRET') && '' !== trim((string) THEMISDB_BUILD_CALLBACK_SECRET),
    'Build callback secret',
    'THEMISDB_BUILD_CALLBACK_SECRET fehlt oder ist leer.'
);
$build_storage = defined('THEMISDB_BUILD_STORAGE_DIR') ? wp_normalize_path((string) THEMISDB_BUILD_STORAGE_DIR) : '';
$web_root = wp_normalize_path(untrailingslashit(ABSPATH)) . '/';
$build_storage_is_absolute = path_is_absolute($build_storage) || (bool) preg_match('/^[A-Za-z]:\//', $build_storage);
$check(
    $build_storage !== ''
    && $build_storage_is_absolute
    && strpos(trailingslashit($build_storage), $web_root) !== 0,
    'Build artifact storage',
    'THEMISDB_BUILD_STORAGE_DIR muss absolut und ausserhalb des WordPress-Webroots liegen.'
);
$check(
    (bool) wp_next_scheduled('themisdb_build_fulfillment_dispatch'),
    'Build dispatch cron',
    'Build-Dispatcher-Cron ist nicht geplant.'
);
$transfer_storage = class_exists('ThemisDB_DB_Transfer_Service')
    ? ThemisDB_DB_Transfer_Service::validate_transfer_storage()
    : new WP_Error('transfer_missing', 'Transfer service missing');
$check(
    !is_wp_error($transfer_storage),
    'Backup transfer storage',
    is_wp_error($transfer_storage) ? $transfer_storage->get_error_message() : 'Transfer-Speicher ist ungueltig.'
);
$receiver_enabled = '1' === (string) get_option('themisdb_db_backup_receiver_enabled', '0');
if ($receiver_enabled) {
    $receiver_secret = trim((string) get_option('themisdb_db_backup_receiver_secret', ''));
    $receiver_source = trim((string) get_option('themisdb_db_backup_receiver_source', ''));
    $check(
        class_exists('ThemisDB_DB_Transfer_Service') && ThemisDB_DB_Transfer_Service::valid_secret($receiver_secret),
        'Backup receiver secret',
        'Transfer-Receiver-Secret muss mindestens 32 Zeichen mit Buchstaben und Zahlen enthalten.'
    );
    $check(
        wp_parse_url($receiver_source, PHP_URL_SCHEME) === 'https',
        'Backup receiver source',
        'Transfer-Receiver benötigt eine exakt freigegebene HTTPS-Source-URL.'
    );
}
$remote_transfer_url = trim((string) get_option('themisdb_db_backup_remote_url', ''));
if ($remote_transfer_url !== '') {
    $check(
        defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
        'Backup transfer cron',
        'Remote-Transfer erfordert DISABLE_WP_CRON=true und einen WP-CLI-System-Cron.'
    );
    $check(
        wp_parse_url($remote_transfer_url, PHP_URL_SCHEME) === 'https',
        'Backup remote URL',
        'Remote-Transfer-URL muss HTTPS verwenden.'
    );
    $check(
        class_exists('ThemisDB_DB_Transfer_Service')
        && ThemisDB_DB_Transfer_Service::valid_secret((string) get_option('themisdb_db_backup_remote_secret', '')),
        'Backup remote secret',
        'Remote-Transfer-Secret muss mindestens 32 Zeichen mit Buchstaben und Zahlen enthalten.'
    );
}
$transfer_multisite = is_multisite() && (
    $receiver_enabled
    || $remote_transfer_url !== ''
);
$check(!$transfer_multisite, 'Backup transfer scope', 'One-way Transfer ist im MVP nur fuer Single-Site freigegeben.');

global $wpdb;
$bridge_table = $wpdb->prefix . 'themisdb_github_links';
$bridge_columns = (array) $wpdb->get_col("SHOW COLUMNS FROM `$bridge_table`");
$bridge_required = array('pr_number', 'pr_url', 'last_comment_id', 'last_review_id', 'last_commit_sha', 'last_patch_hash', 'last_synced_at');
$check(empty(array_diff($bridge_required, $bridge_columns)), 'GitHub schema', 'GitHub-Link-Schema ist nicht vollständig.');

if (class_exists('ThemisDB_Payment_Providers')) {
    $selectable = array_keys(array_filter(
        ThemisDB_Payment_Providers::methods(),
        static function ($method) {
            return !empty($method['selectable']);
        }
    ));
    $check($selectable === array('bank_transfer'), 'Payment mode', 'Nur die vollständig unterstützte Rechnungszahlung darf produktiv auswählbar sein.');
}

$admin_email = (string) get_option('themisdb_support_admin_email', get_option('admin_email'));
$check(is_email($admin_email), 'Support mail recipient', 'Support-Empfängeradresse fehlt oder ist ungültig.');
$check($env_flag('THEMISDB_PRODUCTION_MAIL_VERIFIED'), 'Mail smoke test', 'MAIL_VERIFIED-Attest fehlt; echten Zustelltest in Staging ausführen.');

if (class_exists('ThemisDB_DB_Backup_Service')) {
    $backup_report = ThemisDB_DB_Backup_Service::verify_chain();
    $check(!empty($backup_report['ok']) && (int) $backup_report['count'] > 0, 'Backup chain', 'Mindestens ein verifizierbares Datenbank-Backup fehlt.');
}
$backup_hook = defined('THEMISDB_DB_BACKUP_CRON_HOOK') ? THEMISDB_DB_BACKUP_CRON_HOOK : '';
$check($backup_hook !== '' && (bool) wp_next_scheduled($backup_hook), 'Backup cron', 'Automatisches Datenbank-Backup ist nicht geplant.');
$check($env_flag('THEMISDB_PRODUCTION_RESTORE_VERIFIED'), 'Restore drill', 'RESTORE_VERIFIED-Attest fehlt; Backup in isolierter DB wiederherstellen und prüfen.');

$check($env_flag('THEMISDB_PRODUCTION_E2E_VERIFIED'), 'E2E release', 'E2E_VERIFIED-Attest fehlt; aktuellen Release-Build in Staging testen.');
$check($env_flag('THEMISDB_PRODUCTION_GITHUB_ROUNDTRIP_VERIFIED'), 'GitHub roundtrip', 'GITHUB_ROUNDTRIP_VERIFIED-Attest fehlt; Issue/PR/Kommentar/Patch gegen das Zielrepo testen.');
$check($env_flag('THEMISDB_PRODUCTION_RELEASE_APPROVED'), 'Release approval', 'RELEASE_APPROVED-Attest fehlt; menschliche Freigabe ist erforderlich.');

$blocking_failures = array_values(array_filter($checks, static function ($item) {
    return $item['blocking'] && !$item['ok'];
}));

if (in_array('--json', $argv, true)) {
    echo wp_json_encode(array(
        'ok' => empty($blocking_failures),
        'checks' => $checks,
    ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} else {
    foreach ($checks as $item) {
        printf(
            "%s %s: %s\n",
            $item['ok'] ? '[PASS]' : ($item['blocking'] ? '[FAIL]' : '[WARN]'),
            $item['label'],
            $item['ok'] ? __('Prüfung erfolgreich.') : $item['message']
        );
    }
    printf(
        "\nProduction preflight: %s (%d blocking checks failed)\n",
        empty($blocking_failures) ? 'READY' : 'NOT READY',
        count($blocking_failures)
    );
}

exit(empty($blocking_failures) ? 0 : 1);
