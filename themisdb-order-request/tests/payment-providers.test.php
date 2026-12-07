<?php
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
function __($value, $domain) { return $value; }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function add_settings_error($setting, $code, $message) { $GLOBALS['settings_errors'][] = $code; }
function get_option($key, $default) { return $GLOBALS['provider_settings'] ?? $default; }
class WP_Error {
    public $code;
    public function __construct($code, $message) { $this->code = $code; }
}
require dirname(__DIR__) . '/includes/class-payment-providers.php';
$checks = $failures = 0;
function provider_check($condition, $message) {
    global $checks, $failures;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
}
$methods = ThemisDB_Payment_Providers::methods();
provider_check(count($methods) === 6, 'All requested surfaces and bank transfer are represented');
provider_check($methods['credit_card']['provider'] === 'worldline', 'Credit cards route to the selected Sparkassen service');
provider_check($methods['sparkasse']['provider'] === 'worldline', 'Sparkasse routes to S-Haendlerservice/Worldline');
provider_check($methods['wero']['provider'] === null, 'Wero does not assume unconfirmed provider support');
foreach ($methods as $method => $details) {
    provider_check($details['selectable'] === ($method === 'bank_transfer'), "$method remains gated unless a real adapter exists");
    $result = ThemisDB_Payment_Providers::start_payment($method, 2);
    provider_check($result instanceof WP_Error && $result->code === 'payment_provider_not_implemented', "$method cannot start an external payment");
}
$result = ThemisDB_Payment_Providers::start_payment('unknown', 0);
provider_check($result instanceof WP_Error, 'Unknown payment attempts fail explicitly');
$settings_errors = array();
$clean = ThemisDB_Payment_Providers::sanitize_settings(array(
    'stripe' => array('merchant_id' => '<b>acct_synthetic</b>', 'environment' => 'live', 'credential_reference' => 'THEMISDB_PAYMENT_STRIPE_SANDBOX', 'secret' => 'synthetic-only'),
    'paypal' => array('credential_reference' => 'synthetic-token-not-an-environment-name'),
    'worldline' => array('credential_reference' => array('invalid')),
    'unknown' => array('merchant_id' => 'unsupported'),
));
provider_check(array_keys($clean) === array('stripe', 'paypal', 'worldline'), 'Unknown providers and fields are excluded');
provider_check($clean['stripe']['merchant_id'] === 'acct_synthetic', 'Merchant IDs are sanitized');
provider_check($clean['stripe']['environment'] === 'sandbox', 'Injected live mode cannot enable production');
provider_check($clean['stripe']['credential_reference'] === 'THEMISDB_PAYMENT_STRIPE_SANDBOX', 'Environment variable reference retained without resolving secret');
provider_check(!isset($clean['stripe']['secret']), 'Secret values have no storage field');
provider_check($clean['paypal']['credential_reference'] === '' && $clean['worldline']['credential_reference'] === '', 'Invalid secret-like values are not stored');
provider_check(count($settings_errors) === 2, 'Invalid references produce explicit settings errors');
$provider_settings = $clean;
provider_check(ThemisDB_Payment_Providers::settings() === $clean, 'Prepared configuration round-trips');
foreach (array(null, 'invalid', array('stripe' => 'invalid')) as $invalid) {
    provider_check(count(ThemisDB_Payment_Providers::sanitize_settings($invalid)) === 3, 'Malformed settings produce fixed safe configuration');
}
echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
