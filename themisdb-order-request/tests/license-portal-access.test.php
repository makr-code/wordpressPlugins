<?php
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
function add_shortcode() {}
function add_action() {}
function apply_filters($hook, $value) { return $value; }
function esc_html__($value) { return $value; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
class ThemisDB_License_Manager {
    public static $license = null;
    public static function get_license_by_key($key) { return self::$license; }
}
require dirname(__DIR__) . '/includes/class-license-portal.php';

$portal = new ThemisDB_License_Portal();
$method = new ReflectionMethod($portal, 'render_single_download');
$method->setAccessible(true);
ThemisDB_License_Manager::$license = array(
    'customer_id' => 42,
    'license_key' => 'THEMIS-ENT-SYNTHET-12345678',
    'license_file_data' => array('signed' => true),
);
$checks = $failures = 0;
function license_portal_access_check($condition, $message) {
    global $checks, $failures;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
}

$noCustomer = $method->invoke($portal, 'THEMIS-ENT-SYNTHET-12345678', null);
$wrongCustomer = $method->invoke($portal, 'THEMIS-ENT-SYNTHET-12345678', 7);
$owner = $method->invoke($portal, 'THEMIS-ENT-SYNTHET-12345678', 42);
license_portal_access_check(strpos($noCustomer, 'Access denied.') !== false, 'Missing customer identity fails closed');
license_portal_access_check(strpos($wrongCustomer, 'Access denied.') !== false, 'Foreign customer cannot render license download');
license_portal_access_check(strpos($owner, 'data-key=') !== false, 'Owning customer retains license download');

echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
