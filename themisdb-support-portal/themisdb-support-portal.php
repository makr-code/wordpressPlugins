<?php
/**
 * Plugin Name: ThemisDB Support Portal
 * Plugin URI: https://github.com/makr-code/wordpressPlugins
 * Update URI: https://github.com/makr-code/wordpressPlugins
 * Description: Plugin for ThemisDB.
 * Version: 1.1.1
 * Author: makr-code
 * Author URI: https://github.com/makr-code/wordpressPlugins
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: themisdb-support-portal
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 */
/*
╔═════════════════════════════════════════════════════════════════════╗
║ ThemisDB - Hybrid Database System                                   ║
╠═════════════════════════════════════════════════════════════════════╣
  File:            themisdb-support-portal.php                        ║
    Version:         1.1.1                                              ║
  Last Modified:   2026-03-15                                         ║
  Author:          makr-code                                      ║
╠═════════════════════════════════════════════════════════════════════╣
  Quality Metrics:                                                    ║
    • Maturity Level:  🟢 PRODUCTION-READY                             ║
    • Quality Score:   100.0/100                                      ║
    • Open Issues:     TODOs: 0, Stubs: 0                             ║
╠═════════════════════════════════════════════════════════════════════╣
  Status: ✅ Production Ready                                          ║
╚═════════════════════════════════════════════════════════════════════╝
 */

/**
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Check PHP version
if (version_compare(PHP_VERSION, '7.4', '<')) {
    add_action('admin_notices', function () {
        echo '<div class="error"><p><strong>ThemisDB Support Portal:</strong> Dieses Plugin benötigt PHP 7.4 oder höher. Sie verwenden PHP ' . esc_html(PHP_VERSION) . '</p></div>';
    });
    return;
}

// Plugin constants
define('THEMISDB_SUPPORT_VERSION', '1.1.1');
define('THEMISDB_SUPPORT_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('THEMISDB_SUPPORT_PLUGIN_URL', plugin_dir_url(__FILE__));
define('THEMISDB_SUPPORT_PLUGIN_FILE', __FILE__);

// Load shared updater class (checks plugin directory and parent directory)
$themisdb_updater_local  = THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-themisdb-plugin-updater.php';
$themisdb_updater_shared = dirname(THEMISDB_SUPPORT_PLUGIN_DIR) . '/includes/class-themisdb-plugin-updater.php';

if (file_exists($themisdb_updater_local)) {
    require_once $themisdb_updater_local;
} elseif (file_exists($themisdb_updater_shared)) {
    require_once $themisdb_updater_shared;
}

if (class_exists('ThemisDB_Plugin_Updater')) {
    new ThemisDB_Plugin_Updater(
        THEMISDB_SUPPORT_PLUGIN_FILE,
        'themisdb-support-portal',
        THEMISDB_SUPPORT_VERSION
    );
}

// Include required files
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-database.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-customer-account-repository.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-customer-session-manager.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-customer-context.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-customer-auth.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-license-auth.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-access-recovery.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-queue-router.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-incident-log.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-observability.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-mail-orchestrator.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-status-resolver.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-contract-change-engine.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-contract-termination-engine.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-ticket-manager.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-admin.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-shortcodes.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-dashboard-widget.php';
require_once THEMISDB_SUPPORT_PLUGIN_DIR . 'includes/class-sla-escalation.php';

/**
 * Plugin Name: ThemisDB Support Portal
 * Initialize the plugin on plugins_loaded so all other plugins (e.g.,
 * themisdb-order-request) are already loaded and their classes available.
 */
function themisdb_support_portal_init() {
    ThemisDB_Support_Database::init();
    ThemisDB_Support_Customer_Session_Manager::init();
    ThemisDB_SLA_Escalation::init();
    ThemisDB_Mail_Orchestrator::init();
    ThemisDB_Contract_Change_Engine::init();
    ThemisDB_Contract_Termination_Engine::init();

    if (is_admin()) {
        new ThemisDB_Support_Admin();
        ThemisDB_Support_Dashboard_Widget::init();
    }

    new ThemisDB_Support_License_Auth();
    new ThemisDB_Support_Access_Recovery();
    new ThemisDB_Support_Shortcodes();

    if (is_admin()) {
        themisdb_support_portal_maybe_warn_ticket_manager_conflict();
    }

    load_plugin_textdomain('themisdb-support-portal', false, dirname(plugin_basename(__FILE__)) . '/languages');
}
add_action('plugins_loaded', 'themisdb_support_portal_init');

/**
 * Warn admins when a legacy support ticket manager class is present
 * from a different file/plugin and could indicate mixed deployments.
 */
function themisdb_support_portal_maybe_warn_ticket_manager_conflict() {
    if (!class_exists('ThemisDB_Support_Ticket_Manager') || !class_exists('ThemisDB_SupportPortal_Ticket_Manager')) {
        return;
    }

    // Show warning only for critical legacy state: old class is loaded but
    // the renamed order-plugin class is missing (likely outdated deployment).
    if (class_exists('ThemisDB_Order_Support_Ticket_Manager')) {
        return;
    }

    try {
        $legacy_ref = new ReflectionClass('ThemisDB_Support_Ticket_Manager');
        $portal_ref = new ReflectionClass('ThemisDB_SupportPortal_Ticket_Manager');
    } catch (ReflectionException $e) {
        return;
    }

    $legacy_file = wp_normalize_path((string) $legacy_ref->getFileName());
    $portal_file = wp_normalize_path((string) $portal_ref->getFileName());

    if ($legacy_file === '' || $portal_file === '' || $legacy_file === $portal_file) {
        return;
    }

    add_action('admin_notices', function () use ($legacy_file) {
        if (!current_user_can('manage_options')) {
            return;
        }

        echo '<div class="notice notice-warning"><p>'
            . esc_html__('ThemisDB Support Portal detected an outdated Order plugin ticket class. Please deploy the latest themisdb-order-request version (with ThemisDB_Order_Support_Ticket_Manager) to prevent class conflicts.', 'themisdb-support-portal')
            . '<br><code>' . esc_html($legacy_file) . '</code>'
            . '</p></div>';
    });
}

/**
 * Activation hook – create DB tables and set defaults.
 */
function themisdb_support_portal_activate() {
    ThemisDB_Support_Database::create_tables();

    if (!get_option('themisdb_support_redirect_url')) {
        add_option('themisdb_support_redirect_url', home_url('/support/'));
    }
    if (!get_option('themisdb_support_email_notifications')) {
        add_option('themisdb_support_email_notifications', '1');
    }
    if (!get_option('themisdb_support_status_email_notifications')) {
        add_option('themisdb_support_status_email_notifications', '1');
    }
    if (!get_option('themisdb_support_assignee_email_notifications')) {
        add_option('themisdb_support_assignee_email_notifications', '1');
    }
    if (!get_option('themisdb_support_email_from')) {
        add_option('themisdb_support_email_from', get_option('admin_email'));
    }
    if (!get_option('themisdb_support_email_from_name')) {
        add_option('themisdb_support_email_from_name', get_option('blogname'));
    }
    if (!get_option('themisdb_support_admin_email')) {
        add_option('themisdb_support_admin_email', get_option('admin_email'));
    }
    if (!get_option('themisdb_support_default_assignee_user_id')) {
        add_option('themisdb_support_default_assignee_user_id', 0);
    }
    if (!get_option('themisdb_support_customer_auth_mode')) {
        add_option('themisdb_support_customer_auth_mode', 'wp_user');
    }
    if (!get_option('themisdb_support_customer_profile_sync_enabled')) {
        add_option('themisdb_support_customer_profile_sync_enabled', '0');
    }

    if (!wp_next_scheduled('themisdb_support_customer_session_gc')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'themisdb_support_customer_session_gc');
    }

    flush_rewrite_rules();
}
register_activation_hook(__FILE__, 'themisdb_support_portal_activate');

/**
 * Deactivation hook.
 */
function themisdb_support_portal_deactivate() {
    ThemisDB_SLA_Escalation::deactivate();
    $timestamp = wp_next_scheduled('themisdb_support_customer_session_gc');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'themisdb_support_customer_session_gc');
    }
    flush_rewrite_rules();
}
register_deactivation_hook(__FILE__, 'themisdb_support_portal_deactivate');

/**
 * Determine whether support frontend UI should be rendered on current page.
 *
 * @param WP_Post|null $post Current post object.
 * @return bool
 */
function themisdb_support_should_render_frontend_ui($post = null) {
    if (!is_singular()) {
        return false;
    }

    if (!is_a($post, 'WP_Post')) {
        $post = get_queried_object();
    }

    if (!is_a($post, 'WP_Post')) {
        return false;
    }

    $supported_shortcodes = array(
        'themisdb_support_portal',
        'themisdb_support_login',
        'themisdb_support_login_button',
        'themisdb_support_hub',
        'themisdb_lifecycle_portal',
        'themisdb_cockpit',
    );

    foreach ($supported_shortcodes as $tag) {
        if (has_shortcode((string) $post->post_content, $tag)) {
            return true;
        }
    }

    // Fallback: dedicated support page without manual shortcode embedding.
    $embed_slugs = apply_filters(
        'themisdb_support_embed_page_slugs',
        array('support', 'kundenportal', 'support-portal')
    );

    $slug = sanitize_title((string) $post->post_name);
    return $post->post_type === 'page' && in_array($slug, $embed_slugs, true) && shortcode_exists('themisdb_support_portal');
}

/**
 * Auto-embed support portal on dedicated support pages when no shortcode exists.
 *
 * @param string $content Page content.
 * @return string
 */
function themisdb_support_maybe_embed_portal_into_page($content) {
    if (is_admin() || !is_main_query() || !in_the_loop()) {
        return $content;
    }

    $post = get_post();
    if (!$post instanceof WP_Post || !themisdb_support_should_render_frontend_ui($post)) {
        return $content;
    }

    $supported_shortcodes = array(
        'themisdb_support_portal',
        'themisdb_support_login',
        'themisdb_support_login_button',
        'themisdb_support_hub',
        'themisdb_lifecycle_portal',
        'themisdb_cockpit',
    );

    foreach ($supported_shortcodes as $tag) {
        if (has_shortcode((string) $post->post_content, $tag)) {
            return $content;
        }
    }

    $shortcode = sanitize_title((string) $post->post_name) === 'support' && shortcode_exists('themisdb_support_hub')
        ? '[themisdb_support_hub]'
        : '[themisdb_support_portal]';
    $portal_html = do_shortcode($shortcode);
    if ('' === trim((string) $portal_html)) {
        return $content;
    }

    return $content . "\n" . '<div class="themisdb-support-embedded-portal">' . $portal_html . '</div>';
}
add_filter('the_content', 'themisdb_support_maybe_embed_portal_into_page', 20);

/**
 * Normalize legacy Support content that embedded theme template parts.
 * Kept in the support plugin because the conversion changes plugin semantics.
 */
function themisdb_support_normalize_legacy_page_content($content) {
    $blocks = parse_blocks((string) $content);
    $has_header = false;
    $has_footer = false;
    $main_index = null;
    foreach ($blocks as $index => $block) {
        if ('core/template-part' === $block['blockName']) {
            $slug = $block['attrs']['slug'] ?? '';
            $has_header = $has_header || 'header' === $slug;
            $has_footer = $has_footer || 'footer' === $slug;
        }
        if ('core/group' === $block['blockName'] &&
            'main' === ($block['attrs']['tagName'] ?? '') &&
            in_array('tv3-page-support-main', preg_split('/\s+/', $block['attrs']['className'] ?? ''), true)) {
            $main_index = $index;
        }
    }
    if (!$has_header || !$has_footer || null === $main_index) {
        return $content;
    }

    $legacy_portals = array_filter($blocks, static function ($block) {
        return 'core/shortcode' === $block['blockName'] &&
            '[themisdb_support_portal]' === trim($block['innerHTML']);
    });
    $upgrade_portal = 1 === count($legacy_portals) &&
        shortcode_exists('themisdb_support_hub') &&
        !has_shortcode((string) $content, 'themisdb_support_hub');
    $result = array();
    foreach ($blocks as $index => $block) {
        if ('core/template-part' === $block['blockName'] &&
            in_array($block['attrs']['slug'] ?? '', array('header', 'footer', 'breadcrumbs'), true)) {
            continue;
        }
        if ($index === $main_index) {
            foreach ($block['innerBlocks'] as $child) {
                if ('core/group' === $child['blockName'] &&
                    in_array('tv3-archive-header-shell', preg_split('/\s+/', $child['attrs']['className'] ?? ''), true)) {
                    $remaining_blocks = array();
                    $remaining_content = array();
                    $child_index = 0;
                    foreach ($child['innerContent'] as $part) {
                        if (null === $part) {
                            $header_child = $child['innerBlocks'][$child_index++];
                            if (in_array($header_child['blockName'], array('core/post-title', 'core/post-excerpt'), true)) {
                                continue;
                            }
                            $remaining_blocks[] = $header_child;
                        }
                        $remaining_content[] = $part;
                    }
                    $child['innerBlocks'] = $remaining_blocks;
                    $child['innerContent'] = $remaining_content;
                    $shell_html = implode('', array_filter($remaining_content, 'is_string'));
                    if ($remaining_blocks || !preg_match('/^\s*<div\b[^>]*>\s*<\/div>\s*$/s', $shell_html)) {
                        $result[] = $child;
                    }
                    continue;
                }
                $result[] = $child;
            }
            continue;
        }
        if ('core/shortcode' === $block['blockName'] &&
            '[themisdb_support_portal]' === trim($block['innerHTML']) &&
            $upgrade_portal) {
            $block['innerHTML'] = '[themisdb_support_hub]';
            $block['innerContent'] = array('[themisdb_support_hub]');
        }
        $result[] = $block;
    }

    return serialize_blocks($result);
}

function themisdb_support_unwrap_legacy_page_content($content) {
    if (is_admin() || !is_page('support') || !is_main_query() || !in_the_loop()) {
        return $content;
    }
    return themisdb_support_normalize_legacy_page_content($content);
}
add_filter('the_content', 'themisdb_support_unwrap_legacy_page_content', 8);

function themisdb_support_legacy_hub_context($is_hub, $post) {
    if ($is_hub || !shortcode_exists('themisdb_support_hub')) {
        return $is_hub;
    }
    return has_shortcode(themisdb_support_normalize_legacy_page_content($post->post_content), 'themisdb_support_hub');
}
add_filter('themisdb_support_hub_page_context', 'themisdb_support_legacy_hub_context', 10, 2);

/**
 * Enqueue frontend assets (only on pages that need them).
 */
function themisdb_support_enqueue_scripts() {
    global $post;

    if (!themisdb_support_should_render_frontend_ui($post)) {
        return;
    }

    themisdb_support_enqueue_frontend_assets();
}
add_action('wp_enqueue_scripts', 'themisdb_support_enqueue_scripts');

/**
 * Allow themes to load the same assets/configuration for template-owned UI.
 */
function themisdb_support_enqueue_frontend_assets() {
    $should_enqueue_frontend_style = apply_filters(
        'themisdb_support_portal_enqueue_frontend_style',
        true
    );

    if ($should_enqueue_frontend_style) {
        wp_enqueue_style(
            'themisdb-support-portal-style',
            THEMISDB_SUPPORT_PLUGIN_URL . 'assets/css/support-portal.css',
            array(),
            THEMISDB_SUPPORT_VERSION
        );
    }

    wp_enqueue_style('dashicons');
    wp_enqueue_script(
        'themisdb-support-portal-script',
        THEMISDB_SUPPORT_PLUGIN_URL . 'assets/js/support-portal.js',
        array('jquery'),
        THEMISDB_SUPPORT_VERSION,
        true
    );

    wp_localize_script('themisdb-support-portal-script', 'themisdbSupport', array(
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('themisdb_support_nonce'),
        'contactNonce' => wp_create_nonce('themisdb_contact_nonce'),
        'ownsOrderOverlay' => true,
        'strings' => array(
            'loading'               => __('Lädt...', 'themisdb-support-portal'),
            'error'                 => __('Ein Fehler ist aufgetreten', 'themisdb-support-portal'),
            'success'               => __('Erfolgreich gespeichert', 'themisdb-support-portal'),
            'verifying'             => __('Lizenz wird verifiziert...', 'themisdb-support-portal'),
            'submitting'            => __('Ticket wird übermittelt...', 'themisdb-support-portal'),
            'select_file'           => __('Bitte wählen Sie eine Lizenzdatei aus', 'themisdb-support-portal'),
            'file_read_error'       => __('Die Lizenzdatei konnte nicht gelesen werden. Bitte wählen Sie die Datei erneut aus.', 'themisdb-support-portal'),
            'auth_with_license'     => __('Mit Lizenz anmelden', 'themisdb-support-portal'),
            'submit_ticket'         => __('Ticket senden', 'themisdb-support-portal'),
            'fill_required_fields'  => __('Bitte füllen Sie Betreff und Nachricht aus.', 'themisdb-support-portal'),
        ),
    ));
}

/**
 * Resolve the request IP for public contact throttling.
 */
function themisdb_support_get_request_ip() {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    return '' !== $ip ? $ip : 'unknown';
}

function themisdb_support_contact_rate_limit_seconds() {
    $seconds = (int) get_option('themisdb_support_contact_rate_limit_seconds', 60);
    return (int) apply_filters('themisdb_support_contact_rate_limit_seconds', max(15, min(900, $seconds)));
}

function themisdb_support_contact_rate_limit_key($email) {
    $identifier = strtolower(trim((string) $email));
    if ('' === $identifier) {
        $identifier = themisdb_support_get_request_ip();
    }

    return 'themisdb_support_cf_rl_' . md5(themisdb_support_get_request_ip() . '|' . $identifier);
}

/**
 * Turn a public contact request into a support ticket owned by the plugin.
 */
function themisdb_support_create_contact_ticket($organization, $email) {
    if (!class_exists('ThemisDB_SupportPortal_Ticket_Manager')) {
        return new WP_Error('support_manager_missing', __('Support-Ticket-System ist nicht verfügbar.', 'themisdb-support-portal'));
    }

    $request_url = home_url('/');
    if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) {
        $request_url = esc_url_raw(home_url(wp_unslash($_SERVER['REQUEST_URI'])));
    }

    $message = implode("\n", array(
        sprintf(__('Behoerde/Institution: %s', 'themisdb-support-portal'), $organization),
        sprintf(__('Dienstliche E-Mail: %s', 'themisdb-support-portal'), $email),
        sprintf(__('Anfragezeitpunkt: %s', 'themisdb-support-portal'), wp_date('d.m.Y H:i')),
        sprintf(__('Anfrageseite: %s', 'themisdb-support-portal'), $request_url),
        sprintf(__('Anfrage-IP: %s', 'themisdb-support-portal'), themisdb_support_get_request_ip()),
    ));

    $ticket_id = ThemisDB_SupportPortal_Ticket_Manager::create_ticket(array(
        'subject' => sprintf(
            __('Systemzugang-Anfrage: %s', 'themisdb-support-portal'),
            $organization
        ),
        'message' => $message,
        'customer_name' => $organization,
        'customer_email' => $email,
        'customer_company' => $organization,
        'priority' => 'normal',
        'user_id' => get_current_user_id(),
    ));

    if (!$ticket_id) {
        return new WP_Error('support_ticket_failed', __('Support-Ticket konnte nicht erstellt werden.', 'themisdb-support-portal'));
    }

    $ticket = ThemisDB_SupportPortal_Ticket_Manager::get_ticket((int) $ticket_id);
    return array(
        'ticket_id' => (int) $ticket_id,
        'ticket_number' => is_array($ticket) ? (string) ($ticket['ticket_number'] ?? '') : '',
    );
}

/**
 * Public AJAX entry point for front-end contact/access-request forms.
 */
function themisdb_support_handle_contact_request() {
    check_ajax_referer('themisdb_contact_nonce', 'nonce');

    $honeypot = isset($_POST['website']) && is_string($_POST['website'])
        ? sanitize_text_field(wp_unslash($_POST['website']))
        : '';
    $organization = isset($_POST['behoerde']) && is_string($_POST['behoerde'])
        ? sanitize_text_field(wp_unslash($_POST['behoerde']))
        : '';
    $email = isset($_POST['email']) && is_string($_POST['email'])
        ? sanitize_email(wp_unslash($_POST['email']))
        : '';

    if ('' !== $honeypot) {
        wp_send_json_success(array(
            'code' => 'ignored_honeypot',
            'message' => __('Ihre Anfrage wurde erfolgreich uebermittelt. Wir melden uns zeitnah.', 'themisdb-support-portal'),
        ));
    }

    $key = themisdb_support_contact_rate_limit_key($email);
    $locked_until = (int) get_transient($key);
    if ($locked_until > time()) {
        wp_send_json_error(array(
            'code' => 'rate_limited',
            'message' => __('Bitte warten Sie kurz, bevor Sie eine weitere Anfrage senden.', 'themisdb-support-portal'),
            'retry_after' => $locked_until - time(),
        ), 429);
    }

    if ('' === $organization || !is_email($email)) {
        wp_send_json_error(array(
            'code' => 'invalid_input',
            'message' => __('Bitte Behoerde und dienstliche E-Mail-Adresse eingeben.', 'themisdb-support-portal'),
        ), 400);
    }

    $seconds = themisdb_support_contact_rate_limit_seconds();
    if (!set_transient($key, time() + $seconds, $seconds)) {
        wp_send_json_error(array(
            'code' => 'rate_limit_unavailable',
            'message' => __('Die Anfrage kann derzeit nicht verarbeitet werden.', 'themisdb-support-portal'),
        ), 503);
    }
    $result = themisdb_support_create_contact_ticket($organization, $email);
    if (is_wp_error($result)) {
        wp_send_json_error(array(
            'code' => $result->get_error_code(),
            'message' => $result->get_error_message(),
        ), 500);
    }

    $message = __('Ihre Anfrage wurde als Support-Ticket gespeichert. Wir melden uns zeitnah.', 'themisdb-support-portal');
    if (!empty($result['ticket_number'])) {
        $message = sprintf(
            __('Ihre Anfrage wurde als Support-Ticket %s gespeichert. Wir melden uns zeitnah.', 'themisdb-support-portal'),
            $result['ticket_number']
        );
    }

    wp_send_json_success(array(
        'code' => 'ticket_created',
        'message' => $message,
        'ticket_id' => (int) $result['ticket_id'],
        'ticket_number' => (string) $result['ticket_number'],
    ));
}
add_action('wp_ajax_themisdb_contact', 'themisdb_support_handle_contact_request');
add_action('wp_ajax_nopriv_themisdb_contact', 'themisdb_support_handle_contact_request');

/**
 * Enqueue admin assets (only on this plugin's pages).
 */
function themisdb_support_admin_enqueue_scripts($hook) {
    if (strpos($hook, 'themisdb-support') === false) {
        return;
    }

    $admin_style_file = THEMISDB_SUPPORT_PLUGIN_DIR . 'assets/css/admin.css';
    $admin_script_file = THEMISDB_SUPPORT_PLUGIN_DIR . 'assets/js/admin.js';
    $admin_style_version = file_exists($admin_style_file) ? (string) filemtime($admin_style_file) : THEMISDB_SUPPORT_VERSION;
    $admin_script_version = file_exists($admin_script_file) ? (string) filemtime($admin_script_file) : THEMISDB_SUPPORT_VERSION;

    wp_enqueue_style(
        'themisdb-support-admin-style',
        THEMISDB_SUPPORT_PLUGIN_URL . 'assets/css/admin.css',
        array(),
        $admin_style_version
    );

    wp_enqueue_script(
        'themisdb-support-admin-script',
        THEMISDB_SUPPORT_PLUGIN_URL . 'assets/js/admin.js',
        array('jquery'),
        $admin_script_version,
        true
    );

    wp_localize_script('themisdb-support-admin-script', 'themisdbSupportAdmin', array(
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('themisdb_support_admin_nonce'),
        'strings' => array(
            'replying'         => __('Antwort wird gesendet...', 'themisdb-support-portal'),
            'send_reply'       => __('Antwort senden', 'themisdb-support-portal'),
            'confirm_close'    => __('Ticket wirklich schließen?', 'themisdb-support-portal'),
            'saving_assignment' => __('Speichert...', 'themisdb-support-portal'),
            'save_assignment'   => __('Speichern', 'themisdb-support-portal'),
            'processing_bulk'   => __('Bulk-Aktion wird ausgefuehrt...', 'themisdb-support-portal'),
            'ticket_singular'   => __('%d Ticket', 'themisdb-support-portal'),
            'ticket_plural'     => __('%d Tickets', 'themisdb-support-portal'),
            'error'             => __('Ein Fehler ist aufgetreten', 'themisdb-support-portal'),
        ),
    ));
}
add_action('admin_enqueue_scripts', 'themisdb_support_admin_enqueue_scripts');
