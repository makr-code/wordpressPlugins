<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Payment routing preparation only: no remote calls or payment verification. */
class ThemisDB_Payment_Providers {
    public static function providers() {
        return array(
            'stripe' => 'Stripe',
            'paypal' => 'PayPal',
            'worldline' => 'S-Haendlerservice / Worldline',
        );
    }

    public static function methods() {
        return array(
            'bank_transfer' => array('label' => __('Banküberweisung (Rechnung)', 'themisdb-order-request'), 'provider' => null, 'selectable' => true),
            'stripe' => array('label' => __('Stripe (Adapter nicht implementiert)', 'themisdb-order-request'), 'provider' => 'stripe', 'selectable' => false),
            'paypal' => array('label' => __('PayPal (Adapter nicht implementiert)', 'themisdb-order-request'), 'provider' => 'paypal', 'selectable' => false),
            'credit_card' => array('label' => __('Kreditkarte via Worldline (vorbereitet, nicht verfügbar)', 'themisdb-order-request'), 'provider' => 'worldline', 'selectable' => false),
            'sparkasse' => array('label' => __('Sparkasse / S-Händlerservice (vorbereitet, nicht verfügbar)', 'themisdb-order-request'), 'provider' => 'worldline', 'selectable' => false),
            'wero' => array('label' => __('Wero (Anbieterfreigabe ausstehend, nicht verfügbar)', 'themisdb-order-request'), 'provider' => null, 'selectable' => false),
        );
    }

    public static function sanitize_settings($input) {
        $clean = array();
        foreach (self::providers() as $provider => $label) {
            $values = is_array($input) && isset($input[$provider]) && is_array($input[$provider]) ? $input[$provider] : array();
            $clean[$provider] = array('environment' => 'sandbox', 'merchant_id' => '', 'credential_reference' => '');
            if (isset($values['merchant_id']) && is_string($values['merchant_id'])) {
                $clean[$provider]['merchant_id'] = sanitize_text_field($values['merchant_id']);
            }
            $reference = $values['credential_reference'] ?? '';
            if (is_string($reference) && preg_match('/^THEMISDB_PAYMENT_[A-Z0-9_]+$/D', $reference)) {
                $clean[$provider]['credential_reference'] = $reference;
            } elseif ($reference !== '') {
                add_settings_error('themisdb_payment_providers', 'invalid_' . $provider, sprintf(
                    __('%s: Nur den Namen einer Umgebungsvariable mit Präfix THEMISDB_PAYMENT_ eintragen, keine Zugangsdaten.', 'themisdb-order-request'), $label
                ));
            }
        }
        return $clean;
    }

    public static function settings() {
        $saved = get_option('themisdb_payment_providers', array());
        $settings = array();
        foreach (self::providers() as $provider => $label) {
            $settings[$provider] = array(
                'environment' => 'sandbox',
                'merchant_id' => is_string($saved[$provider]['merchant_id'] ?? null) ? $saved[$provider]['merchant_id'] : '',
                'credential_reference' => is_string($saved[$provider]['credential_reference'] ?? null) ? $saved[$provider]['credential_reference'] : '',
            );
        }
        return $settings;
    }

    public static function start_payment($method, $payment_id) {
        // A future adapter must validate persisted amount/currency and authenticated callbacks.
        return new WP_Error('payment_provider_not_implemented',
            __('Online-Zahlungen sind noch nicht angebunden. Es wurde keine Zahlung gestartet.', 'themisdb-order-request'));
    }

    public static function render_settings() {
        $settings = self::settings();
        echo '<h2>' . esc_html__('Zahlungsanbieter vorbereiten', 'themisdb-order-request') . '</h2>';
        settings_errors('themisdb_payment_providers');
        echo '<p>' . esc_html__('Nur Sandbox-Vorbereitung. Keine API-Aufrufe, Webhooks oder Abbuchungen. Wero benötigt eine gesondert bestätigte Anbieterfreigabe; Sparkasse bezeichnet hier S-Händlerservice/Worldline, keine eigene Zahlungsart.', 'themisdb-order-request') . '</p>';
        echo '<table class="form-table">';
        foreach (self::providers() as $provider => $label) {
            echo '<tr><th scope="row">' . esc_html($label) . '</th><td>';
            $base = 'themisdb_payment_providers[' . $provider . ']';
            echo '<p>' . esc_html__('Status: Adapter nicht implementiert; Sandbox, nicht zahlungsbereit.', 'themisdb-order-request') . '</p>';
            echo '<p><label>' . esc_html__('Händler-/Account-ID', 'themisdb-order-request') .
                ' <input type="text" name="' . esc_attr($base . '[merchant_id]') . '" value="' . esc_attr($settings[$provider]['merchant_id']) . '" class="regular-text"></label></p>';
            echo '<p><label>' . esc_html__('Credential-Referenz (nur Umgebungsvariablenname)', 'themisdb-order-request') .
                ' <input type="text" name="' . esc_attr($base . '[credential_reference]') . '" value="' . esc_attr($settings[$provider]['credential_reference']) . '" placeholder="THEMISDB_PAYMENT_..." class="regular-text" autocomplete="off"></label></p>';
            echo '</td></tr>';
        }
        echo '</table>';
    }
}
