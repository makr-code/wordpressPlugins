<?php
if (!defined('ABSPATH')) {
    exit;
}

class ThemisDB_Support_Access_Recovery {
    const TTL = 1800;
    const PREFIX = 'themisdb_license_recovery_';

    public function __construct() {
        foreach (array('wp_ajax_', 'wp_ajax_nopriv_') as $hook) {
            add_action($hook . 'themisdb_license_recovery_request', array($this, 'request'));
        }
        foreach (array('admin_post_', 'admin_post_nopriv_') as $hook) {
            add_action($hook . 'themisdb_license_recovery', array($this, 'download'));
        }
        add_action('themisdb_license_recovery_expire', array($this, 'expire'));
    }

    public static function available() {
        return class_exists('ThemisDB_Order_Manager') && class_exists('ThemisDB_License_Manager');
    }

    public function expire($name) {
        if (is_string($name) && preg_match('/^themisdb_license_recovery_[a-f0-9]{64}$/D', $name)) {
            delete_option($name);
        }
    }

    private function eligible_license($order) {
        if (!$order || $order['product_type'] !== 'database' ||
            !in_array($order['status'], array('confirmed', 'active'), true)) {
            return null;
        }
        $license = ThemisDB_License_Manager::get_license_by_order($order['id']);
        if (!$license || $license['license_status'] !== 'active' || empty($license['license_file_data']) ||
            (!empty($license['expiry_date']) && (strtotime($license['expiry_date']) === false || strtotime($license['expiry_date']) <= time()))) {
            return null;
        }
        return $license;
    }

    /** Queue only to the already persisted address; never change account ownership. */
    public function issue($email, $order_number) {
        if (!self::available()) {
            return new WP_Error('recovery_unavailable', __('Lizenzwiederherstellung ist derzeit nicht verfügbar.', 'themisdb-support-portal'));
        }
        $order = ThemisDB_Order_Manager::get_order_by_number($order_number);
        if (!$order || strcasecmp($order['customer_email'], $email) !== 0) {
            return false;
        }
        $license = $this->eligible_license($order);
        if (!$license) {
            return false;
        }
        $token = bin2hex(random_bytes(32));
        $name = self::PREFIX . hash('sha256', $token);
        $record = array('order_id' => (int) $order['id'], 'license_id' => (int) $license['id'],
            'email' => $order['customer_email'], 'expires' => time() + self::TTL);
        if (!add_option($name, $record, '', false)) {
            return new WP_Error('recovery_store_failed', __('Wiederherstellungslink konnte nicht gespeichert werden.', 'themisdb-support-portal'));
        }
        if (!wp_schedule_single_event($record['expires'], 'themisdb_license_recovery_expire', array($name))) {
            delete_option($name);
            return new WP_Error('recovery_cleanup_failed', __('Wiederherstellung konnte nicht vorbereitet werden.', 'themisdb-support-portal'));
        }
        $url = add_query_arg(array('action' => 'themisdb_license_recovery', 'token' => $token), admin_url('admin-post.php'));
        $body = sprintf(
            __("Sie haben eine neue Kopie Ihrer ThemisDB-Lizenzdatei angefordert.\n\nÖffnen Sie den folgenden Link und bestätigen Sie den Download:\n%s\n\nDer Link gilt 30 Minuten und kann einmal verwendet werden. Wenn Sie dies nicht angefordert haben, ignorieren Sie diese E-Mail. Es wurden weder Passwort noch Lizenz geändert.", 'themisdb-support-portal'),
            $url
        );
        if (!wp_mail($order['customer_email'], __('ThemisDB: Lizenzdatei wiederherstellen', 'themisdb-support-portal'), $body)) {
            delete_option($name);
            wp_clear_scheduled_hook('themisdb_license_recovery_expire', array($name));
            return new WP_Error('recovery_mail_failed', __('Wiederherstellungs-E-Mail konnte nicht versendet werden.', 'themisdb-support-portal'));
        }
        return true;
    }

    public function request() {
        check_ajax_referer('themisdb_support_nonce', 'nonce');
        $email = isset($_POST['email']) && is_string($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        $number = isset($_POST['order_number']) && is_string($_POST['order_number']) ? sanitize_text_field(wp_unslash($_POST['order_number'])) : '';
        if (!is_email($email) || $number === '' || strlen($number) > 100) {
            wp_send_json_error(array('message' => __('Bitte eine gültige E-Mail-Adresse und Bestellnummer eingeben.', 'themisdb-support-portal')), 400);
            return;
        }
        if (!self::available()) {
            wp_send_json_error(array('message' => __('Lizenzwiederherstellung ist derzeit nicht verfügbar. Bitte den Support kontaktieren.', 'themisdb-support-portal')), 503);
            return;
        }
        // Hash identifiers; no email addresses or IP addresses in transient names.
		$keys = array(
			'themisdb_recovery_email_' . hash_hmac( 'sha256', strtolower( $email ), wp_salt( 'nonce' ) ),
			'themisdb_recovery_ip_' . hash_hmac(
				'sha256',
				isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
				wp_salt( 'nonce' )
			),
		);
        foreach ($keys as $key) {
            if ((int) get_transient($key) >= 5) {
                wp_send_json_error(array('message' => __('Zu viele Anfragen. Bitte in einer Stunde erneut versuchen.', 'themisdb-support-portal')), 429);
                return;
            }
        }
        foreach ($keys as $key) {
            if (!set_transient($key, (int) get_transient($key) + 1, HOUR_IN_SECONDS)) {
                error_log('ThemisDB recovery: request throttle could not be stored');
                wp_send_json_error(array('message' => __('Die Anfrage konnte nicht verarbeitet werden. Bitte später erneut versuchen.', 'themisdb-support-portal')), 503);
                return;
            }
        }
        $result = $this->issue($email, $number);
        if (is_wp_error($result)) {
            // Same public response for absent accounts and delivery errors to avoid account enumeration.
            error_log('ThemisDB recovery: ' . $result->get_error_code());
        }
        wp_send_json_success(array('message' => __('Wenn Bestellnummer und hinterlegte E-Mail-Adresse zu einer gültigen Lizenz gehören, erhalten Sie einen Link. Prüfen Sie auch den Spamordner. Falls keine E-Mail ankommt, wenden Sie sich an den Support.', 'themisdb-support-portal')));
    }

    public function redeem($token, $consume = false) {
        if (!self::available() || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return new WP_Error('invalid_recovery', __('Der Link ist ungültig, abgelaufen oder bereits verwendet.', 'themisdb-support-portal'));
        }
        $name = self::PREFIX . hash('sha256', $token);
        $record = get_option($name);
        if (!is_array($record) || empty($record['expires']) || $record['expires'] <= time()) {
            return new WP_Error('expired_recovery', __('Der Link ist ungültig, abgelaufen oder bereits verwendet.', 'themisdb-support-portal'));
        }
        $order = ThemisDB_Order_Manager::get_order($record['order_id']);
        $license = $this->eligible_license($order);
        if (!$license || (int) $license['id'] !== $record['license_id'] || $order['customer_email'] !== $record['email']) {
            return new WP_Error('recovery_changed', __('Die Lizenz kann nicht wiederhergestellt werden. Bitte den Support kontaktieren.', 'themisdb-support-portal'));
        }
        $content = is_array($license['license_file_data']) ? wp_json_encode($license['license_file_data']) : $license['license_file_data'];
        $decoded = is_string($content) ? json_decode($content, true) : null;
        if (!is_array($decoded) || empty($decoded['signature']) || ($decoded['license_key'] ?? '') !== $license['license_key']) {
            return new WP_Error('invalid_license_file', __('Die Lizenzdatei ist nicht verfügbar. Bitte den Support kontaktieren.', 'themisdb-support-portal'));
        }
        if ($consume) {
            global $wpdb;
            // Compare-and-delete is atomic, including when two requests already loaded the token.
            $deleted = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                $name, maybe_serialize($record)
            ));
            if ($deleted !== 1) {
                error_log('ThemisDB recovery: token could not be consumed or was already used');
                return new WP_Error('recovery_consumed', __('Der Link konnte nicht eingelöst werden oder wurde bereits verwendet.', 'themisdb-support-portal'));
            }
            wp_cache_delete($name, 'options');
            wp_clear_scheduled_hook('themisdb_license_recovery_expire', array($name));
        }
        return array('content' => $content, 'filename' => 'themisdb-license.json');
    }

    public function download() {
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
		$consume = ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) === 'POST';
		$input   = $consume ? $_POST : $_GET;
		$token   = isset( $input['token'] ) && is_string( $input['token'] )
			? sanitize_text_field( wp_unslash( $input['token'] ) )
			: '';
        if ($consume) {
            check_admin_referer('themisdb_recovery_' . hash('sha256', $token));
        }
        $result = $this->redeem($token, $consume);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), '', array('response' => 400));
        }
        if ($consume) {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="themisdb-license.json"');
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The validated JSON is served as an attachment, not HTML.
            echo $result['content'];
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        ?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title><?php esc_html_e('Lizenzdatei wiederherstellen', 'themisdb-support-portal'); ?></title></head><body>
        <main><h1><?php esc_html_e('Lizenzdatei wiederherstellen', 'themisdb-support-portal'); ?></h1>
        <p><?php esc_html_e('Der Download kann einmal gestartet werden. Bewahren Sie die Datei sicher auf. Dieser Vorgang meldet Sie nicht an und ändert kein Passwort.', 'themisdb-support-portal'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="themisdb_license_recovery">
            <input type="hidden" name="token" value="<?php echo esc_attr($token); ?>">
            <?php wp_nonce_field('themisdb_recovery_' . hash('sha256', $token)); ?>
            <button type="submit"><?php esc_html_e('Lizenzdatei jetzt herunterladen', 'themisdb-support-portal'); ?></button>
        </form></main></body></html><?php
        exit;
    }
}
