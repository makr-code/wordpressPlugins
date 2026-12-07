<?php
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
class WP_Error {
    public $code, $message, $data;
    public function __construct($code, $message, $data = array()) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
}
class WP_REST_Request {
    private $headers;
    public function __construct(array $headers) { $this->headers = $headers; }
    public function get_header($name) { return $this->headers[$name] ?? null; }
}
class LicenseApiDatabaseDouble {
    public $prefix = 'fixture_';
    public function prepare($sql, ...$args) { return $sql; }
    public function get_var($sql) { return $this->prefix . 'themisdb_license_audit_log'; }
    public function get_charset_collate() { return ''; }
    public function insert() { return true; }
}
function add_action() {}
function get_option($name, $default = '') { return $GLOBALS['options'][$name] ?? $default; }
function current_time($format) { return '2026-01-01 00:00:00'; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim((string) $value); }
function is_wp_error($value) { return $value instanceof WP_Error; }
require dirname(__DIR__) . '/includes/class-license-api.php';

$GLOBALS['wpdb'] = new LicenseApiDatabaseDouble();
$api = new ThemisDB_License_API();
$checks = $failures = 0;
function license_api_auth_check($condition, $message) {
    global $checks, $failures;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
}

$GLOBALS['options'] = array('themisdb_license_api_key' => 'ordinary-key');
$result = $api->check_admin_api_key(new WP_REST_Request(array('Authorization' => 'Bearer ordinary-key')));
license_api_auth_check(is_wp_error($result) && $result->data['status'] === 503, 'Unset admin secret fails closed');

$GLOBALS['options']['themisdb_license_admin_secret'] = 'admin-secret';
$result = $api->check_admin_api_key(new WP_REST_Request(array('Authorization' => 'Bearer ordinary-key')));
license_api_auth_check(is_wp_error($result) && $result->data['status'] === 403, 'Ordinary API key cannot reach admin endpoint');
$GLOBALS['options']['themisdb_license_admin_secret'] = 'ordinary-key';
$result = $api->check_admin_api_key(new WP_REST_Request(array(
    'Authorization' => 'Bearer ordinary-key',
    'X-ThemisDB-Admin-Secret' => 'ordinary-key',
)));
license_api_auth_check(is_wp_error($result) && $result->data['status'] === 503, 'Admin secret must differ from ordinary API key');
$GLOBALS['options']['themisdb_license_admin_secret'] = 'admin-secret';
$result = $api->check_admin_api_key(new WP_REST_Request(array(
    'Authorization' => 'Bearer ordinary-key',
    'X-ThemisDB-Admin-Secret' => 'wrong',
)));
license_api_auth_check(is_wp_error($result), 'Wrong admin secret is rejected');
$result = $api->check_admin_api_key(new WP_REST_Request(array(
    'Authorization' => 'Bearer ordinary-key',
    'X-ThemisDB-Admin-Secret' => 'admin-secret',
)));
license_api_auth_check($result === true, 'Separate configured admin secret authorizes operation');

echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
