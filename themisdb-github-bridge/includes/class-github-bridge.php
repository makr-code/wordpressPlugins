<?php

if (!defined('ABSPATH')) {
    exit;
}

class ThemisDB_GitHub_Bridge {

    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public static function activate() {
        global $wpdb;

        $table = $wpdb->prefix . 'themisdb_github_links';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source_plugin varchar(64) NOT NULL,
            source_type varchar(64) NOT NULL,
            source_id bigint(20) unsigned NOT NULL,
            repository varchar(255) NOT NULL,
            issue_number int(11) NOT NULL,
            issue_url varchar(512) NOT NULL,
            issue_state varchar(32) NOT NULL DEFAULT 'open',
            pr_number int(11) unsigned NOT NULL DEFAULT 0,
            pr_url varchar(512) NOT NULL DEFAULT '',
            pr_state varchar(32) NOT NULL DEFAULT '',
            last_comment_id bigint(20) unsigned NOT NULL DEFAULT 0,
            last_review_id bigint(20) unsigned NOT NULL DEFAULT 0,
            last_commit_sha varchar(64) NOT NULL DEFAULT '',
            last_patch_hash char(64) NOT NULL DEFAULT '',
            last_synced_at datetime DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_source (source_plugin, source_type, source_id),
            KEY issue_number (issue_number),
            KEY source_plugin (source_plugin)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
        $schema_ready = self::ensure_link_columns($table);

        add_option('themisdb_github_bridge_enabled', '0');
        add_option('themisdb_github_bridge_repository', '');
        add_option('themisdb_github_bridge_token', '');
        add_option('themisdb_github_bridge_sync_order_tickets', '1');
        add_option('themisdb_github_bridge_sync_support_tickets', '1');
        add_option('themisdb_github_bridge_order_labels', 'order,support');
        add_option('themisdb_github_bridge_support_labels', 'support,portal');
        update_option('themisdb_github_bridge_schema_version', $schema_ready ? '1' : '0');

        if ($schema_ready && !wp_next_scheduled('themisdb_github_bridge_sync_links')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'themisdb_github_bridge_sync_links');
        }
    }

    /**
     * Add round-trip sync columns to existing installations.
     *
     * @param string $table GitHub links table name.
     */
    private static function ensure_link_columns($table) {
        global $wpdb;

        $columns = (array) $wpdb->get_col("SHOW COLUMNS FROM `$table`");
        $migrations = array(
            'pr_number' => 'int(11) unsigned NOT NULL DEFAULT 0',
            'pr_url' => "varchar(512) NOT NULL DEFAULT ''",
            'pr_state' => "varchar(32) NOT NULL DEFAULT ''",
            'last_comment_id' => 'bigint(20) unsigned NOT NULL DEFAULT 0',
            'last_review_id' => 'bigint(20) unsigned NOT NULL DEFAULT 0',
            'last_commit_sha' => "varchar(64) NOT NULL DEFAULT ''",
            'last_patch_hash' => "char(64) NOT NULL DEFAULT ''",
            'last_synced_at' => 'datetime DEFAULT NULL',
        );

        foreach ($migrations as $column => $definition) {
            if (in_array($column, $columns, true)) {
                continue;
            }
            if ($wpdb->query("ALTER TABLE `$table` ADD COLUMN `$column` $definition") === false) {
                return false;
            }
        }

        $columns = (array) $wpdb->get_col("SHOW COLUMNS FROM `$table`");
        foreach (array_keys($migrations) as $column) {
            if (!in_array($column, $columns, true)) {
                return false;
            }
        }

        return true;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('init', array($this, 'upgrade_schema'), 20);
        add_filter('http_request_args', array($this, 'filter_github_http_request_args'), 10, 2);

        add_action('themisdb_order_support_ticket_created', array($this, 'handle_order_ticket_created'), 10, 2);
        add_action('themisdb_support_portal_ticket_created', array($this, 'handle_support_portal_ticket_created'), 10, 3);
        add_action('themisdb_github_bridge_sync_links', array($this, 'sync_all_links'));
    }

    /**
     * Upgrade existing link tables after plugin updates.
     */
    public function upgrade_schema() {
        if (get_option('themisdb_github_bridge_schema_version', '') === '1') {
            return;
        }

        self::activate();
    }

    /**
     * Centralize GitHub API headers for all plugin HTTP calls.
     */
    public function filter_github_http_request_args($args, $url) {
        $url = (string) $url;
        if ('' === $url || false === strpos($url, 'api.github.com/')) {
            return $args;
        }

        $args = is_array($args) ? $args : array();
        $headers = isset($args['headers']) && is_array($args['headers']) ? $args['headers'] : array();

        $bridge_headers = ThemisDB_GitHub_Client::get_base_headers();

        // Keep explicit per-plugin Authorization headers if they exist.
        if (isset($headers['Authorization']) || isset($headers['authorization'])) {
            unset($bridge_headers['Authorization']);
        }

        $args['headers'] = array_merge($bridge_headers, $headers);

        if (!isset($args['timeout']) || (int) $args['timeout'] <= 0) {
            $args['timeout'] = 25;
        }

        return $args;
    }

    public function add_admin_menu() {
        add_options_page(
            __('ThemisDB GitHub Bridge', 'themisdb-github-bridge'),
            __('ThemisDB GitHub Bridge', 'themisdb-github-bridge'),
            'manage_options',
            'themisdb-github-bridge',
            array($this, 'render_settings_page')
        );
    }

    public function register_settings() {
        register_setting('themisdb_github_bridge_settings', 'themisdb_github_bridge_enabled');
        register_setting('themisdb_github_bridge_settings', 'themisdb_github_bridge_repository', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('themisdb_github_bridge_settings', 'themisdb_github_bridge_token', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('themisdb_github_bridge_settings', 'themisdb_github_bridge_sync_order_tickets');
        register_setting('themisdb_github_bridge_settings', 'themisdb_github_bridge_sync_support_tickets');
        register_setting('themisdb_github_bridge_settings', 'themisdb_github_bridge_order_labels');
        register_setting('themisdb_github_bridge_settings', 'themisdb_github_bridge_support_labels');
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $links = $this->get_recent_links();
        $health_report = $this->get_bridge_health_report();
        $consumer_statuses = $this->get_bridge_consumer_statuses();
        $page_slug = 'themisdb-github-bridge';
        $active_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings';
        $allowed_tabs = array('settings', 'links');

        if (!in_array($active_tab, $allowed_tabs, true)) {
            $active_tab = 'settings';
        }

        $tab_url = static function ($tab) use ($page_slug) {
            return admin_url('options-general.php?page=' . $page_slug . '&tab=' . $tab);
        };
        ?>
        <div class="wrap">
            <style>
                .themisdb-tab-content { background: #fff; border: 1px solid #c3c4c7; border-top: none; padding: 20px 24px; }
                .themisdb-tab-content > :first-child,
                .themisdb-tab-content .themisdb-admin-modules:first-child,
                .themisdb-tab-content .card:first-child,
                .themisdb-tab-content form:first-child { margin-top: 0; }
                .themisdb-admin-modules { display: grid; gap: 20px; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); margin: 0 0 24px; }
                .themisdb-admin-modules .card, .themisdb-tab-content .card { margin: 0; max-width: none; padding: 20px 24px; }
                .themisdb-tab-toolbar { display: flex; gap: 8px; flex-wrap: wrap; margin: 0 0 16px; }
                .themisdb-status-list { margin: 0; }
                .themisdb-status-list li { margin: 0 0 8px; }
                .themisdb-status-badge { border-radius: 999px; display: inline-block; font-size: 11px; font-weight: 600; letter-spacing: 0.02em; line-height: 1; margin-right: 8px; padding: 5px 8px; text-transform: uppercase; }
                .themisdb-status-ok { background: #e7f8ee; color: #146c2e; }
                .themisdb-status-warning { background: #fff4e5; color: #8f4f00; }
            </style>

            <h1 class="wp-heading-inline"><?php esc_html_e('ThemisDB GitHub Bridge', 'themisdb-github-bridge'); ?></h1>
            <a href="<?php echo esc_url($tab_url('settings')); ?>" class="page-title-action"><?php esc_html_e('Einstellungen bearbeiten', 'themisdb-github-bridge'); ?></a>
            <a href="<?php echo esc_url($tab_url('links')); ?>" class="page-title-action"><?php esc_html_e('Sync-Verknüpfungen', 'themisdb-github-bridge'); ?></a>
            <hr class="wp-header-end">

            <nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e('GitHub Bridge Einstellungen', 'themisdb-github-bridge'); ?>">
                <a href="<?php echo esc_url($tab_url('settings')); ?>" class="nav-tab <?php echo $active_tab === 'settings' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e('Einstellungen', 'themisdb-github-bridge'); ?></a>
                <a href="<?php echo esc_url($tab_url('links')); ?>" class="nav-tab <?php echo $active_tab === 'links' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e('Verknüpfungen', 'themisdb-github-bridge'); ?></a>
            </nav>

            <div class="themisdb-tab-content">
            <?php if ($active_tab === 'settings') : ?>
            <div class="themisdb-admin-modules">
                <div class="card">
                    <h2><?php esc_html_e('Schnellaktionen', 'themisdb-github-bridge'); ?></h2>
                    <div class="themisdb-tab-toolbar">
                        <a href="#themisdb-github-bridge-settings-form" class="button button-primary"><?php esc_html_e('Zur Konfiguration', 'themisdb-github-bridge'); ?></a>
                        <a href="<?php echo esc_url($tab_url('links')); ?>" class="button"><?php esc_html_e('Letzte Verknüpfungen', 'themisdb-github-bridge'); ?></a>
                    </div>
                    <p><?php esc_html_e('Automatisiert GitHub-Issue-Erstellung fuer Order- und Support-Tickets.', 'themisdb-github-bridge'); ?></p>
                </div>
                <div class="card">
                    <h2><?php esc_html_e('Status', 'themisdb-github-bridge'); ?></h2>
                    <table class="widefat striped"><tbody>
                        <tr><th><?php esc_html_e('Bridge aktiv', 'themisdb-github-bridge'); ?></th><td><?php echo esc_html(get_option('themisdb_github_bridge_enabled', '0') === '1' ? 'Aktiv' : 'Inaktiv'); ?></td></tr>
                        <tr><th><?php esc_html_e('Repository', 'themisdb-github-bridge'); ?></th><td><?php echo esc_html((string) get_option('themisdb_github_bridge_repository', '')); ?></td></tr>
                        <tr><th><?php esc_html_e('Links', 'themisdb-github-bridge'); ?></th><td><?php echo esc_html((string) count($links)); ?></td></tr>
                    </tbody></table>
                </div>
                <div class="card">
                    <h2><?php esc_html_e('Bridge-Health', 'themisdb-github-bridge'); ?></h2>
                    <ul class="themisdb-status-list">
                        <?php foreach ($health_report as $check) : ?>
                            <li>
                                <span class="themisdb-status-badge <?php echo $check['ok'] ? 'themisdb-status-ok' : 'themisdb-status-warning'; ?>">
                                    <?php echo esc_html($check['ok'] ? __('OK', 'themisdb-github-bridge') : __('Pruefen', 'themisdb-github-bridge')); ?>
                                </span>
                                <strong><?php echo esc_html($check['label']); ?>:</strong>
                                <?php echo esc_html($check['message']); ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <hr>
                    <h3><?php esc_html_e('Abhaengige Plugins', 'themisdb-github-bridge'); ?></h3>
                    <ul class="themisdb-status-list">
                        <?php foreach ($consumer_statuses as $plugin) : ?>
                            <li>
                                <span class="themisdb-status-badge <?php echo $plugin['active'] ? 'themisdb-status-ok' : 'themisdb-status-warning'; ?>">
                                    <?php echo esc_html($plugin['active'] ? __('Aktiv', 'themisdb-github-bridge') : __('Inaktiv', 'themisdb-github-bridge')); ?>
                                </span>
                                <?php echo esc_html($plugin['label']); ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>

            <form id="themisdb-github-bridge-settings-form" method="post" action="options.php">
                <?php settings_fields('themisdb_github_bridge_settings'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e('Bridge aktiv', 'themisdb-github-bridge'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="themisdb_github_bridge_enabled" value="1" <?php checked(get_option('themisdb_github_bridge_enabled', '0'), '1'); ?>>
                                <?php esc_html_e('GitHub-Sync aktivieren', 'themisdb-github-bridge'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Repository', 'themisdb-github-bridge'); ?></th>
                        <td>
                            <input type="text" class="regular-text" name="themisdb_github_bridge_repository" value="<?php echo esc_attr((string) get_option('themisdb_github_bridge_repository', '')); ?>" placeholder="owner/repo">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('GitHub Token', 'themisdb-github-bridge'); ?></th>
                        <td>
                            <input type="password" class="regular-text" name="themisdb_github_bridge_token" value="<?php echo esc_attr((string) get_option('themisdb_github_bridge_token', '')); ?>" autocomplete="new-password">
                            <p class="description"><?php esc_html_e('Empfohlen: Fine-grained Token mit Issues Read/Write und Pull requests Read/Write.', 'themisdb-github-bridge'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Order Tickets syncen', 'themisdb-github-bridge'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="themisdb_github_bridge_sync_order_tickets" value="1" <?php checked(get_option('themisdb_github_bridge_sync_order_tickets', '1'), '1'); ?>>
                                <?php esc_html_e('Neue Order-Plugin-Tickets als Issues erstellen', 'themisdb-github-bridge'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Support-Portal-Tickets syncen', 'themisdb-github-bridge'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="themisdb_github_bridge_sync_support_tickets" value="1" <?php checked(get_option('themisdb_github_bridge_sync_support_tickets', '1'), '1'); ?>>
                                <?php esc_html_e('Neue Support-Portal-Tickets als Issues erstellen', 'themisdb-github-bridge'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Order Labels', 'themisdb-github-bridge'); ?></th>
                        <td>
                            <input type="text" class="regular-text" name="themisdb_github_bridge_order_labels" value="<?php echo esc_attr((string) get_option('themisdb_github_bridge_order_labels', 'order,support')); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Support Labels', 'themisdb-github-bridge'); ?></th>
                        <td>
                            <input type="text" class="regular-text" name="themisdb_github_bridge_support_labels" value="<?php echo esc_attr((string) get_option('themisdb_github_bridge_support_labels', 'support,portal')); ?>">
                        </td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>
            <?php else : ?>
            <div class="card">
            <h2><?php esc_html_e('Letzte Sync-Verknuepfungen', 'themisdb-github-bridge'); ?></h2>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Quelle', 'themisdb-github-bridge'); ?></th>
                        <th><?php esc_html_e('Datensatz-ID', 'themisdb-github-bridge'); ?></th>
                        <th><?php esc_html_e('Repository', 'themisdb-github-bridge'); ?></th>
                        <th><?php esc_html_e('GitHub', 'themisdb-github-bridge'); ?></th>
                        <th><?php esc_html_e('Status', 'themisdb-github-bridge'); ?></th>
                        <th><?php esc_html_e('Letzter Sync', 'themisdb-github-bridge'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($links)) : ?>
                        <tr><td colspan="6"><?php esc_html_e('Noch keine Verknuepfungen vorhanden.', 'themisdb-github-bridge'); ?></td></tr>
                    <?php else : ?>
                        <?php foreach ($links as $link) : ?>
                            <tr>
                                <td><?php echo esc_html($link['source_plugin'] . ' / ' . $link['source_type']); ?></td>
                                <td><?php echo esc_html((string) $link['source_id']); ?></td>
                                <td><?php echo esc_html($link['repository']); ?></td>
                                <td>
                                    <?php if (!empty($link['issue_url']) && !empty($link['issue_number'])) : ?>
                                        <a href="<?php echo esc_url($link['issue_url']); ?>" target="_blank" rel="noopener noreferrer">
                                            Issue #<?php echo esc_html((string) $link['issue_number']); ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if (!empty($link['pr_url']) && !empty($link['pr_number'])) : ?>
                                        <?php if (!empty($link['issue_url'])) : ?><br><?php endif; ?>
                                        <a href="<?php echo esc_url($link['pr_url']); ?>" target="_blank" rel="noopener noreferrer">
                                            PR #<?php echo esc_html((string) $link['pr_number']); ?>
                                        </a>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo esc_html(
                                        !empty($link['pr_state'])
                                            ? $link['pr_state']
                                            : ($link['issue_state'] ?? 'open')
                                    ); ?>
                                </td>
                                <td>
                                    <?php
                                    echo esc_html(
                                        !empty($link['last_synced_at'])
                                            ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($link['last_synced_at']))
                                            : __('Noch nicht', 'themisdb-github-bridge')
                                    );
                                    ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
            </div>
        </div>
        <?php
    }

    public function handle_order_ticket_created($ticket_id, $payload = array()) {
        if (get_option('themisdb_github_bridge_sync_order_tickets', '1') !== '1') {
            return;
        }

        if (!class_exists('ThemisDB_Order_Support_Ticket_Manager')) {
            return;
        }

        $ticket = ThemisDB_Order_Support_Ticket_Manager::get_ticket($ticket_id);
        if (!$ticket) {
            return;
        }

        if (!empty($ticket['github_issue_number'])) {
            return;
        }

        $title = sprintf('[Order Support #%d] %s', intval($ticket_id), (string) ($ticket['subject'] ?? 'Support Ticket'));
        $body = $this->build_order_ticket_body($ticket);
        $labels = $this->parse_labels(get_option('themisdb_github_bridge_order_labels', 'order,support'));

        $this->create_issue_for_source('themisdb-order-request', 'support_ticket', $ticket_id, $title, $body, $labels, $ticket);
    }

    /**
     * Create or reuse the GitHub issue for one order support ticket.
     *
     * @param int $ticket_id Order support ticket ID.
     * @return array|WP_Error
     */
    public function create_order_support_issue($ticket_id) {
        if (!class_exists('ThemisDB_Order_Support_Ticket_Manager')) {
            return new WP_Error('order_support_unavailable', 'Order-Support ist nicht verfügbar.');
        }

        $ticket = ThemisDB_Order_Support_Ticket_Manager::get_ticket($ticket_id);
        if (!$ticket) {
            return new WP_Error('ticket_not_found', 'Order-Support-Ticket wurde nicht gefunden.');
        }

        $title = sprintf('[Order Support #%d] %s', intval($ticket_id), (string) ($ticket['subject'] ?? 'Support Ticket'));
        return $this->create_issue_for_source(
            'themisdb-order-request',
            'support_ticket',
            $ticket_id,
            $title,
            $this->build_order_ticket_body($ticket),
            $this->parse_labels(get_option('themisdb_github_bridge_order_labels', 'order,support')),
            $ticket
        );
    }

    public function handle_support_portal_ticket_created($ticket_id, $ticket_data = array(), $raw_payload = array()) {
        if (get_option('themisdb_github_bridge_sync_support_tickets', '1') !== '1') {
            return;
        }

        if (!class_exists('ThemisDB_SupportPortal_Ticket_Manager')) {
            return;
        }

        $ticket = ThemisDB_SupportPortal_Ticket_Manager::get_ticket($ticket_id);
        if (!$ticket) {
            $ticket = is_array($ticket_data) ? $ticket_data : array();
            $ticket['id'] = $ticket_id;
        }

        $title = sprintf('[Support Portal #%d] %s', intval($ticket_id), (string) ($ticket['subject'] ?? 'Support Ticket'));
        $body = $this->build_support_ticket_body($ticket, $raw_payload);
        $labels = $this->parse_labels(get_option('themisdb_github_bridge_support_labels', 'support,portal'));

        $this->create_issue_for_source('themisdb-support-portal', 'support_ticket', $ticket_id, $title, $body, $labels, $ticket);
    }

    /**
     * Create or reuse the GitHub issue for one support ticket.
     *
     * @param int $ticket_id Support ticket ID.
     * @return array|WP_Error
     */
    public function create_support_issue($ticket_id) {
        if (!class_exists('ThemisDB_SupportPortal_Ticket_Manager')) {
            return new WP_Error('support_unavailable', 'Support-Portal ist nicht verfügbar.');
        }

        $ticket = ThemisDB_SupportPortal_Ticket_Manager::get_ticket($ticket_id);
        if (!$ticket) {
            return new WP_Error('ticket_not_found', 'Support-Ticket wurde nicht gefunden.');
        }

        $title = sprintf('[Support Portal #%d] %s', intval($ticket_id), (string) ($ticket['subject'] ?? 'Support Ticket'));
        return $this->create_issue_for_source(
            'themisdb-support-portal',
            'support_ticket',
            $ticket_id,
            $title,
            $this->build_support_ticket_body($ticket),
            $this->parse_labels(get_option('themisdb_github_bridge_support_labels', 'support,portal')),
            $ticket
        );
    }

    /**
     * Create a pull request from an existing branch for one support ticket.
     *
     * @param int    $ticket_id Support ticket ID.
     * @param string $head Source branch.
     * @param string $base Target branch.
     * @return array|WP_Error
     */
    public function create_support_pull_request($ticket_id, $head, $base = 'main') {
        if (get_option('themisdb_github_bridge_enabled', '0') !== '1') {
            return new WP_Error('bridge_disabled', 'GitHub Bridge ist deaktiviert.');
        }
        if (!class_exists('ThemisDB_SupportPortal_Ticket_Manager')) {
            return new WP_Error('support_unavailable', 'Support-Portal ist nicht verfügbar.');
        }

        $ticket = ThemisDB_SupportPortal_Ticket_Manager::get_ticket($ticket_id);
        if (!$ticket) {
            return new WP_Error('ticket_not_found', 'Support-Ticket wurde nicht gefunden.');
        }

        $link = $this->get_link_for_source('themisdb-support-portal', 'support_ticket', $ticket_id);
        if (!empty($link['pr_number'])) {
            return new WP_Error('pull_request_exists', 'Für dieses Ticket ist bereits ein Pull Request verknüpft.');
        }
        $lock_name = $this->acquire_creation_lock('themisdb-support-portal', 'support_ticket', $ticket_id);
        if (!$lock_name) {
            return new WP_Error('github_creation_in_progress', 'Für dieses Ticket läuft bereits eine GitHub-Erzeugung.');
        }

        try {
            $link = $this->get_link_for_source('themisdb-support-portal', 'support_ticket', $ticket_id);
            if (!empty($link['pr_number'])) {
                return $link;
            }

            $pending = $this->get_pending_creation('themisdb-support-portal', 'support_ticket', $ticket_id, 'pull_request');
            if (!empty($pending['pr_number'])) {
                if (!$this->store_pull_request_link('themisdb-support-portal', 'support_ticket', intval($ticket_id), $pending)) {
                    return new WP_Error('github_link_save_failed', 'Der vorhandene GitHub Pull Request konnte weiterhin nicht lokal verknuepft werden.');
                }
                $this->clear_pending_creation('themisdb-support-portal', 'support_ticket', $ticket_id, 'pull_request');
                return $pending;
            }

            $repository = (string) get_option('themisdb_github_bridge_repository', '');
            $body = $this->build_support_ticket_body($ticket);
            if (!empty($link['issue_number'])) {
                $body .= "\n\nCloses #" . intval($link['issue_number']);
            }

            $result = ThemisDB_GitHub_Client::create_pull_request(
                $repository,
                (string) get_option('themisdb_github_bridge_token', ''),
                sprintf('[Support Portal #%d] %s', intval($ticket_id), (string) ($ticket['subject'] ?? 'Support Ticket')),
                $body,
                $head,
                $base
            );
            if (is_wp_error($result)) {
                return $result;
            }
            if (!$this->store_pull_request_link('themisdb-support-portal', 'support_ticket', intval($ticket_id), $result)) {
                $this->remember_pending_creation('themisdb-support-portal', 'support_ticket', $ticket_id, 'pull_request', $result);
                return new WP_Error('github_link_save_failed', sprintf('Pull Request #%d wurde erstellt, aber konnte lokal nicht verknuepft werden. Nicht erneut erzeugen.', intval($result['pr_number'])));
            }

            $this->add_ticket_integration_message(
                $ticket_id,
                sprintf(
                    '<p><strong>GitHub Pull Request erstellt:</strong> <a href="%s" target="_blank" rel="noopener noreferrer">#%d</a></p>',
                    esc_url($result['pr_url']),
                    intval($result['pr_number'])
                ),
                'github:pull-request-created:' . intval($result['pr_number'])
            );

            do_action('themisdb_github_bridge_pull_request_created', 'themisdb-support-portal', 'support_ticket', intval($ticket_id), $result, $ticket);
            return $result;
        } finally {
            $this->release_creation_lock($lock_name);
        }
    }

    /**
     * Import new GitHub comments, reviews and PR patches into a support ticket.
     *
     * @param int $ticket_id Support ticket ID.
     * @return array|WP_Error
     */
    public function sync_support_ticket($ticket_id) {
        return $this->sync_ticket_source('themisdb-support-portal', $ticket_id);
    }

    /**
     * Sync an order-plugin support ticket through the shared ticket timeline.
     *
     * @param int $ticket_id Order support ticket ID.
     * @return array|WP_Error
     */
    public function sync_order_ticket($ticket_id) {
        return $this->sync_ticket_source('themisdb-order-request', $ticket_id);
    }

    /**
     * Import linked GitHub activity for one supported ticket source.
     *
     * @param string $source_plugin Source plugin.
     * @param int    $ticket_id Ticket ID.
     * @return array|WP_Error
     */
    private function sync_ticket_source($source_plugin, $ticket_id) {
        if (get_option('themisdb_github_bridge_enabled', '0') !== '1') {
            return new WP_Error('bridge_disabled', 'GitHub Bridge ist deaktiviert.');
        }
        if (!class_exists('ThemisDB_SupportPortal_Ticket_Manager')) {
            return new WP_Error('support_unavailable', 'Support-Portal ist nicht verfügbar.');
        }

        $link = $this->get_link_for_source($source_plugin, 'support_ticket', intval($ticket_id));
        if (!$link) {
            return new WP_Error('link_not_found', 'Für dieses Ticket existiert keine GitHub-Verknüpfung.');
        }

        $repository = (string) ($link['repository'] ?? '');
        $token = (string) get_option('themisdb_github_bridge_token', '');
        if ('' === trim($token)) {
            return new WP_Error('missing_token', 'GitHub Token fehlt.');
        }
        $last_comment_id = intval($link['last_comment_id'] ?? 0);
        $last_review_id = intval($link['last_review_id'] ?? 0);
        $new_comment_id = $last_comment_id;
        $new_review_id = $last_review_id;
        $comment_numbers = array_values(array_filter(array(
            intval($link['issue_number'] ?? 0),
            intval($link['pr_number'] ?? 0),
        )));
        $comment_numbers = array_values(array_unique($comment_numbers));
        $comment_count = 0;
        $issue_state = sanitize_key($link['issue_state'] ?? 'open');

        if (!empty($link['issue_number'])) {
            $issue = ThemisDB_GitHub_Client::get_repository_json(
                $repository,
                $token,
                'issues/' . intval($link['issue_number'])
            );
            if (is_wp_error($issue)) {
                return $issue;
            }
            $issue_state = sanitize_key($issue['state'] ?? $issue_state);
        }

        foreach ($comment_numbers as $resource_number) {
            $comments = $this->get_all_repository_json(
                $repository,
                $token,
                'issues/' . intval($resource_number) . '/comments'
            );
            if (is_wp_error($comments)) {
                return $comments;
            }

            foreach ($comments as $comment) {
                $comment_id = intval($comment['id'] ?? 0);
                if ($comment_id <= $last_comment_id || empty($comment['body'])) {
                    continue;
                }
                $imported_id = $this->add_ticket_integration_message(
                    $ticket_id,
                    $this->format_github_comment_message($resource_number, $comment),
                    'github:comment:' . $comment_id
                );
                if ($imported_id === false) {
                    return new WP_Error('github_import_failed', 'GitHub-Kommentar konnte nicht im Ticket gespeichert werden.');
                }
                $new_comment_id = max($new_comment_id, $comment_id);
                if ($imported_id > 0) {
                    $comment_count++;
                }
            }
        }

        $review_count = 0;
        $patch_count = 0;
        $patch_hash = (string) ($link['last_patch_hash'] ?? '');
        $head_sha = (string) ($link['last_commit_sha'] ?? '');
        $pr_state = (string) ($link['pr_state'] ?? '');
        if (!empty($link['pr_number'])) {
            $pr_number = intval($link['pr_number']);
            $pull = ThemisDB_GitHub_Client::get_repository_json($repository, $token, 'pulls/' . $pr_number);
            if (is_wp_error($pull)) {
                return $pull;
            }
            $pr_state = !empty($pull['merged']) ? 'merged' : sanitize_key($pull['state'] ?? $pr_state);
            $head_sha = sanitize_text_field($pull['head']['sha'] ?? $head_sha);

            $reviews = $this->get_all_repository_json(
                $repository,
                $token,
                'pulls/' . $pr_number . '/reviews'
            );
            if (is_wp_error($reviews)) {
                return $reviews;
            }
            foreach ($reviews as $review) {
                $review_id = intval($review['id'] ?? 0);
                if ($review_id <= $last_review_id || empty($review['body'])) {
                    continue;
                }
                $imported_id = $this->add_ticket_integration_message(
                    $ticket_id,
                    $this->format_github_review_message($pr_number, $review),
                    'github:review:' . $review_id
                );
                if ($imported_id === false) {
                    return new WP_Error('github_import_failed', 'GitHub-Review konnte nicht im Ticket gespeichert werden.');
                }
                $new_review_id = max($new_review_id, $review_id);
                if ($imported_id > 0) {
                    $review_count++;
                }
            }

            $files = $this->get_all_repository_json(
                $repository,
                $token,
                'pulls/' . $pr_number . '/files'
            );
            if (is_wp_error($files)) {
                return $files;
            }
            $new_patch_hash = hash('sha256', wp_json_encode(array_values($files)));
            if ($new_patch_hash !== $patch_hash && !empty($files)) {
                $imported_id = $this->add_ticket_integration_message(
                    $ticket_id,
                    $this->format_github_patch_message($pr_number, $files),
                    'github:patch:' . $pr_number . ':' . $new_patch_hash
                );
                if ($imported_id === false) {
                    return new WP_Error('github_import_failed', 'GitHub-Patch konnte nicht im Ticket gespeichert werden.');
                }
                if ($imported_id >= 0) {
                    $patch_hash = $new_patch_hash;
                    $patch_count = $imported_id > 0 ? 1 : 0;
                }
            }
        }

        global $wpdb;
        $cursor_saved = $wpdb->update(
            $wpdb->prefix . 'themisdb_github_links',
            array(
                'issue_state' => $issue_state,
                'pr_state' => $pr_state,
                'last_comment_id' => $new_comment_id,
                'last_review_id' => $new_review_id,
                'last_commit_sha' => $head_sha,
                'last_patch_hash' => $patch_hash,
                'last_synced_at' => current_time('mysql'),
            ),
            array('id' => intval($link['id']))
        );
        if ($cursor_saved === false) {
            return new WP_Error('github_cursor_failed', 'GitHub-Sync-Cursor konnte nicht gespeichert werden.');
        }

        return array(
            'comments' => $comment_count,
            'reviews' => $review_count,
            'patches' => $patch_count,
            'pr_state' => $pr_state,
            'head_sha' => $head_sha,
        );
    }

    /**
     * Sync all linked support tickets from the scheduled job.
     */
    public function sync_all_links() {
        if (get_option('themisdb_github_bridge_enabled', '0') !== '1') {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'themisdb_github_links';
        $links = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $table WHERE source_type = %s",
                'support_ticket'
            ),
            ARRAY_A
        );
        foreach ((array) $links as $link) {
            $result = $link['source_plugin'] === 'themisdb-order-request'
                ? $this->sync_order_ticket(intval($link['source_id']))
                : $this->sync_support_ticket(intval($link['source_id']));
            if (is_wp_error($result)) {
                error_log('ThemisDB GitHub Bridge: sync failed for support ticket #' . intval($link['source_id']) . ': ' . $result->get_error_message());
            }
        }
    }

    private function format_github_comment_message($resource_number, $comment) {
        $author = sanitize_text_field($comment['user']['login'] ?? 'GitHub');
        $url = esc_url($comment['html_url'] ?? '');
        $body = trim(wp_strip_all_tags((string) ($comment['body'] ?? '')));
        return sprintf(
            '<p><strong>GitHub Kommentar %s von %s:</strong></p><blockquote>%s</blockquote>',
            '' !== $url ? '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">#' . intval($resource_number) . '</a>' : '#' . intval($resource_number),
            esc_html($author),
            nl2br(esc_html($body), false)
        );
    }

    private function format_github_review_message($pr_number, $review) {
        $author = sanitize_text_field($review['user']['login'] ?? 'GitHub');
        $state = sanitize_text_field($review['state'] ?? 'reviewed');
        $body = trim(wp_strip_all_tags((string) ($review['body'] ?? '')));
        return sprintf(
            '<p><strong>GitHub Review zu PR #%d von %s (%s):</strong></p><blockquote>%s</blockquote>',
            intval($pr_number),
            esc_html($author),
            esc_html($state),
            nl2br(esc_html($body), false)
        );
    }

    private function format_github_patch_message($pr_number, $files) {
        $sections = array();
        foreach (array_slice((array) $files, 0, 10) as $file) {
            $filename = sanitize_text_field($file['filename'] ?? 'unbekannte Datei');
            $patch = (string) ($file['patch'] ?? '');
            if ('' === $patch) {
                $patch = sprintf('%s: %d additions, %d deletions', sanitize_key($file['status'] ?? 'modified'), intval($file['additions'] ?? 0), intval($file['deletions'] ?? 0));
            }
            $sections[] = $filename . "\n" . substr($patch, 0, 1200);
        }

        return sprintf(
            '<p><strong>GitHub Patch-Update zu PR #%d:</strong></p><pre><code>%s</code></pre>',
            intval($pr_number),
            esc_html(implode("\n\n", $sections))
        );
    }

    private function add_ticket_integration_message($ticket_id, $message, $external_ref) {
        if (!class_exists('ThemisDB_SupportPortal_Ticket_Manager')) {
            return false;
        }

        return ThemisDB_SupportPortal_Ticket_Manager::add_integration_message(intval($ticket_id), $message, $external_ref);
    }

    /**
     * Fetch all pages from a paginated GitHub collection endpoint.
     *
     * @param string $repository owner/repo.
     * @param string $token GitHub token.
     * @param string $endpoint Repository-relative endpoint.
     * @return array|WP_Error
     */
    private function get_all_repository_json($repository, $token, $endpoint) {
        $items = array();
        $per_page = 100;

        for ($page = 1; $page <= 20; $page++) {
            $response = ThemisDB_GitHub_Client::get_repository_json(
                $repository,
                $token,
                $endpoint,
                array(
                    'per_page' => $per_page,
                    'page' => $page,
                )
            );
            if (is_wp_error($response)) {
                return $response;
            }
            if (!is_array($response)) {
                return new WP_Error('github_pagination_error', 'GitHub-Sammlung konnte nicht gelesen werden.');
            }

            $items = array_merge($items, $response);
            if (count($response) < $per_page) {
                break;
            }
        }

        return $items;
    }

    private function create_issue_for_source($source_plugin, $source_type, $source_id, $title, $body, $labels, $ticket = array()) {
        if (get_option('themisdb_github_bridge_enabled', '0') !== '1') {
            return new WP_Error('bridge_disabled', 'GitHub Bridge ist deaktiviert.');
        }

        $link = $this->get_link_for_source($source_plugin, $source_type, $source_id);
        if (!empty($link['issue_number'])) {
            return $link;
        }

        $pending = $this->get_pending_creation($source_plugin, $source_type, $source_id, 'issue');
        if (!empty($pending['issue_number'])) {
            if (!$this->store_link(
                $source_plugin,
                $source_type,
                intval($source_id),
                (string) $pending['repository'],
                intval($pending['issue_number']),
                (string) $pending['issue_url'],
                (string) $pending['issue_state']
            )) {
                return new WP_Error('github_link_save_failed', 'Das vorhandene GitHub-Issue konnte weiterhin nicht lokal verknuepft werden.');
            }
            $this->clear_pending_creation($source_plugin, $source_type, $source_id, 'issue');
            return $pending;
        }

        $lock_name = $this->acquire_creation_lock($source_plugin, $source_type, $source_id);
        if (!$lock_name) {
            return new WP_Error('github_creation_in_progress', 'Für dieses Ticket läuft bereits eine GitHub-Erzeugung.');
        }

        try {
            $link = $this->get_link_for_source($source_plugin, $source_type, $source_id);
            if (!empty($link['issue_number'])) {
                return $link;
            }

            $repository = (string) get_option('themisdb_github_bridge_repository', '');
            $token = (string) get_option('themisdb_github_bridge_token', '');
            $result = ThemisDB_GitHub_Client::create_issue($repository, $token, $title, $body, $labels);
            if (is_wp_error($result)) {
                error_log('ThemisDB GitHub Bridge: issue creation failed for ' . $source_plugin . ' #' . intval($source_id) . ': ' . $result->get_error_message());
                return $result;
            }
            if (!$this->store_link(
                $source_plugin,
                $source_type,
                intval($source_id),
                (string) $result['repository'],
                intval($result['issue_number']),
                (string) $result['issue_url'],
                (string) $result['issue_state']
            )) {
                $this->remember_pending_creation($source_plugin, $source_type, $source_id, 'issue', $result);
                return new WP_Error('github_link_save_failed', sprintf('Issue #%d wurde erstellt, aber konnte lokal nicht verknuepft werden. Nicht erneut erzeugen.', intval($result['issue_number'])));
            }

            do_action('themisdb_github_bridge_issue_created', $source_plugin, $source_type, intval($source_id), $result, $ticket);
            return $result;
        } finally {
            $this->release_creation_lock($lock_name);
        }
    }

    /**
     * Return the persisted GitHub link for one source record.
     */
    public function get_link_for_source($source_plugin, $source_type, $source_id) {
        global $wpdb;

        $table = $wpdb->prefix . 'themisdb_github_links';
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table WHERE source_plugin = %s AND source_type = %s AND source_id = %d LIMIT 1",
            $source_plugin,
            $source_type,
            intval($source_id)
        ), ARRAY_A);
    }

    private function store_link($source_plugin, $source_type, $source_id, $repository, $issue_number, $issue_url, $issue_state) {
        global $wpdb;

        $table = $wpdb->prefix . 'themisdb_github_links';
        $existing = $this->get_link_for_source($source_plugin, $source_type, $source_id);
        $data = array(
            'repository' => sanitize_text_field($repository),
            'issue_number' => intval($issue_number),
            'issue_url' => esc_url_raw($issue_url),
            'issue_state' => sanitize_key($issue_state),
        );
        if ($existing) {
            return $wpdb->update($table, $data, array('id' => intval($existing['id']))) !== false;
        }

        return $wpdb->insert($table, array_merge(array(
            'source_plugin' => sanitize_text_field($source_plugin),
            'source_type' => sanitize_text_field($source_type),
            'source_id' => intval($source_id),
        ), $data)) !== false;
    }

    private function store_pull_request_link($source_plugin, $source_type, $source_id, $result) {
        global $wpdb;

        $table = $wpdb->prefix . 'themisdb_github_links';
        $existing = $this->get_link_for_source($source_plugin, $source_type, $source_id);
        $repository = sanitize_text_field($result['repository'] ?? get_option('themisdb_github_bridge_repository', ''));
        $data = array(
            'repository' => $repository,
            'pr_number' => intval($result['pr_number'] ?? 0),
            'pr_url' => esc_url_raw($result['pr_url'] ?? ''),
            'pr_state' => sanitize_key($result['pr_state'] ?? 'open'),
            'last_commit_sha' => sanitize_text_field($result['head_sha'] ?? ''),
        );

        if ($existing) {
            return $wpdb->update($table, $data, array('id' => intval($existing['id']))) !== false;
        }

        return $wpdb->insert($table, array_merge(array(
            'source_plugin' => sanitize_text_field($source_plugin),
            'source_type' => sanitize_text_field($source_type),
            'source_id' => intval($source_id),
            'issue_number' => 0,
            'issue_url' => '',
            'issue_state' => 'open',
        ), $data)) !== false;
    }

    /**
     * Acquire a short database-backed lock around one GitHub creation.
     */
    private function acquire_creation_lock($source_plugin, $source_type, $source_id) {
        $name = 'themisdb_gh_create_' . md5($source_plugin . '|' . $source_type . '|' . intval($source_id));
        $created = (int) get_option($name, 0);
        if ($created > time() - 300) {
            return '';
        }
        if ($created > 0) {
            delete_option($name);
        }

        return add_option($name, (string) time(), '', false) ? $name : '';
    }

    /**
     * Release a previously acquired creation lock.
     */
    private function release_creation_lock($name) {
        if ('' !== $name) {
            delete_option($name);
        }
    }

    private function pending_creation_option_name($source_plugin, $source_type, $source_id, $resource_type) {
        return 'themisdb_gh_pending_' . md5($source_plugin . '|' . $source_type . '|' . intval($source_id) . '|' . $resource_type);
    }

    private function get_pending_creation($source_plugin, $source_type, $source_id, $resource_type) {
        $pending = get_option($this->pending_creation_option_name($source_plugin, $source_type, $source_id, $resource_type), array());
        return is_array($pending) ? $pending : array();
    }

    private function remember_pending_creation($source_plugin, $source_type, $source_id, $resource_type, $result) {
        update_option($this->pending_creation_option_name($source_plugin, $source_type, $source_id, $resource_type), (array) $result, false);
    }

    private function clear_pending_creation($source_plugin, $source_type, $source_id, $resource_type) {
        delete_option($this->pending_creation_option_name($source_plugin, $source_type, $source_id, $resource_type));
    }

    private function get_recent_links() {
        global $wpdb;

        $table = $wpdb->prefix . 'themisdb_github_links';
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return array();
        }

        return $wpdb->get_results("SELECT * FROM $table ORDER BY created_at DESC LIMIT 20", ARRAY_A);
    }

    private function get_bridge_health_report() {
        $enabled = get_option('themisdb_github_bridge_enabled', '0') === '1';
        $repository = trim((string) get_option('themisdb_github_bridge_repository', ''));
        $token = trim((string) get_option('themisdb_github_bridge_token', ''));

        $repository_valid = (bool) preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repository);

        return array(
            array(
                'label' => __('Bridge aktiviert', 'themisdb-github-bridge'),
                'ok' => $enabled,
                'message' => $enabled
                    ? __('GitHub Bridge ist aktiv.', 'themisdb-github-bridge')
                    : __('Bridge ist deaktiviert. GitHub-Sync und Datenabrufe sind dann nicht verfuegbar.', 'themisdb-github-bridge'),
            ),
            array(
                'label' => __('Repository', 'themisdb-github-bridge'),
                'ok' => $repository_valid,
                'message' => $repository_valid
                    ? sprintf(__('Konfiguriert als %s.', 'themisdb-github-bridge'), $repository)
                    : __('Bitte im Format owner/repo konfigurieren.', 'themisdb-github-bridge'),
            ),
            array(
                'label' => __('Token', 'themisdb-github-bridge'),
                'ok' => $token !== '',
                'message' => $token !== ''
                    ? __('Token gesetzt.', 'themisdb-github-bridge')
                    : __('Kein Token gesetzt. API-Aufrufe werden sehr schnell limitiert.', 'themisdb-github-bridge'),
            ),
        );
    }

    private function get_bridge_consumer_statuses() {
        $known_plugins = array(
            array('label' => 'ThemisDB Release Timeline', 'slug' => 'themisdb-release-timeline/themisdb-release-timeline.php'),
            array('label' => 'ThemisDB Downloads', 'slug' => 'themisdb-downloads/themisdb-downloads.php'),
            array('label' => 'ThemisDB Compendium Downloads', 'slug' => 'themisdb-compendium-downloads/themisdb-compendium-downloads.php'),
            array('label' => 'ThemisDB Wiki Integration', 'slug' => 'themisdb-wiki-integration/themisdb-wiki-integration.php'),
            array('label' => 'ThemisDB TCO Calculator', 'slug' => 'themisdb-tco-calculator/themisdb-tco-calculator.php'),
            array('label' => 'ThemisDB Order Request', 'slug' => 'themisdb-order-request/themisdb-order-request.php'),
            array('label' => 'ThemisDB Graph Navigation V2', 'slug' => 'themisdb-graph-navigation-v2/themisdb-graph-navigation-v2.php'),
        );

        $statuses = array();
        foreach ($known_plugins as $plugin) {
            $statuses[] = array(
                'label' => $plugin['label'],
                'active' => $this->is_plugin_active_by_slug($plugin['slug']),
            );
        }

        return $statuses;
    }

    private function is_plugin_active_by_slug($slug) {
        $active_plugins = (array) get_option('active_plugins', array());
        if (in_array($slug, $active_plugins, true)) {
            return true;
        }

        if (is_multisite()) {
            $network_active = (array) get_site_option('active_sitewide_plugins', array());
            return isset($network_active[$slug]);
        }

        return false;
    }

    private function parse_labels($csv) {
        return array_values(array_filter(array_map('sanitize_key', array_map('trim', explode(',', (string) $csv)))));
    }

    private function build_order_ticket_body($ticket) {
        $lines = array();
        $lines[] = '## Quelle';
        $lines[] = '- Plugin: themisdb-order-request';
        $lines[] = '- Ticket-ID: #' . intval($ticket['id'] ?? 0);
        $lines[] = '- Prioritaet: ' . sanitize_text_field((string) ($ticket['priority'] ?? 'normal'));
        $lines[] = '- Status: ' . sanitize_text_field((string) ($ticket['status'] ?? 'open'));
        if (!empty($ticket['license_id'])) {
            $lines[] = '- License-ID: ' . intval($ticket['license_id']);
        }
        if (!empty($ticket['order_id'])) {
            $lines[] = '- Order-ID: ' . intval($ticket['order_id']);
        }
        $lines[] = '';
        $lines[] = '## Beschreibung';
        $lines[] = sanitize_text_field((string) ($ticket['subject'] ?? 'Order-Support-Ticket'));
        $lines[] = '';
        $lines[] = '_Kunden- und Nachrichtendaten bleiben aus Datenschutzgruenden im WordPress-Ticketsystem._';

        return implode("\n", $lines);
    }

    private function build_support_ticket_body($ticket, $raw_payload = array()) {
        $lines = array();
        $lines[] = '## Quelle';
        $lines[] = '- Plugin: themisdb-support-portal';
        $lines[] = '- Ticket-ID: #' . intval($ticket['id'] ?? 0);
        $lines[] = '- Prioritaet: ' . sanitize_text_field((string) ($ticket['priority'] ?? 'normal'));
        $lines[] = '- Status: ' . sanitize_text_field((string) ($ticket['status'] ?? 'open'));
        $lines[] = '';
        $lines[] = '## Beschreibung';
        $lines[] = sanitize_text_field((string) ($ticket['subject'] ?? 'Support-Ticket'));
        $lines[] = '';
        $lines[] = '_Kunden- und Nachrichtendaten bleiben aus Datenschutzgruenden im WordPress-Ticketsystem._';

        return implode("\n", $lines);
    }
}
