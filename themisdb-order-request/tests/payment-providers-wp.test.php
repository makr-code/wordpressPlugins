<?php
/** Read-only WordPress rendering and registration checks. */
if (PHP_SAPI !== 'cli' || empty($argv[1])) {
    exit("Usage: php payment-providers-wp.test.php C:\\path\\to\\wp-load.php\n");
}
$_SERVER['REQUEST_METHOD'] = 'GET';
require $argv[1];
require_once ABSPATH . 'wp-admin/includes/template.php';
$checks = $failures = 0;
function provider_wp_check($condition, $message) {
    global $checks, $failures;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
}
ob_start();
ThemisDB_Payment_Providers::render_settings();
$admin_html = ob_get_clean();
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="UTF-8">' . $admin_html);
$xpath = new DOMXPath($dom);
foreach (ThemisDB_Payment_Providers::providers() as $provider => $label) {
    foreach (array('merchant_id', 'credential_reference') as $field) {
        provider_wp_check($xpath->query('//input[@name="themisdb_payment_providers[' . $provider . '][' . $field . ']"]')->length === 1,
            "$provider/$field configuration is rendered");
    }
}
provider_wp_check($xpath->query('//input[@type="password"]')->length === 0, 'No secret entry fields exist');
provider_wp_check(strpos($admin_html, 'Sandbox') !== false && strpos($admin_html, 'Wero') !== false, 'Preparation status and unconfirmed Wero support are visible');
$order = array(
    'product_edition' => 'enterprise', 'modules' => array(), 'training_modules' => array(),
    'customer_name' => 'Synthetic', 'customer_email' => 'synthetic@example.invalid',
    'customer_type' => 'consumer', 'legal_terms_accepted' => 1, 'legal_privacy_accepted' => 1,
    'legal_withdrawal_acknowledged' => 1, 'total_amount' => 220, 'currency' => 'EUR',
    'payment_method' => 'credit_card',
);
$shortcodes = (new ReflectionClass('ThemisDB_Order_Shortcodes'))->newInstanceWithoutConstructor();
$summary = new ReflectionMethod($shortcodes, 'render_step_summary');
$summary->setAccessible(true);
ob_start();
$summary->invoke($shortcodes, $order);
$html = ob_get_clean();
$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
$xpath = new DOMXPath($dom);
foreach (ThemisDB_Payment_Providers::methods() as $method => $details) {
    $nodes = $xpath->query('//input[@name="payment_method" and @value="' . $method . '"]');
    provider_wp_check($nodes->length === 1 && $nodes->item(0)->hasAttribute('disabled') === !$details['selectable'],
        "$method availability is rendered correctly");
}
provider_wp_check($xpath->query('//input[@value="bank_transfer" and @checked]')->length === 1, 'Stored planned selection falls back visually to bank transfer');
provider_wp_check($xpath->query('//input[@disabled and @checked]')->length === 0, 'No unavailable payment is selected');
echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
