<?php
/** Real recovery workflow with memory-only options, scheduling, mail and business data. */
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('HOUR_IN_SECONDS', 3600);
function __($value, $domain) { return $value; }
function esc_html_e($value, $domain) { echo htmlspecialchars($value); }
function esc_attr($value) { return htmlspecialchars($value); }
function esc_url($value) { return htmlspecialchars($value); }
function nocache_headers() {}
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="synthetic">'; }
function check_admin_referer($action) {
    if (!$GLOBALS['nonce_valid']) throw new RuntimeException('Invalid download nonce');
}
function add_action($name, $callback) {}
function wp_json_encode($value) { return json_encode($value); }
function maybe_serialize($value) { return serialize($value); }
function is_wp_error($value) { return $value instanceof WP_Error; }
function admin_url($path) { return 'https://example.invalid/wp-admin/' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function add_option($name, $value, $deprecated, $autoload) {
    if ($GLOBALS['store_fail'] || isset($GLOBALS['options'][$name])) return false;
    $GLOBALS['options'][$name] = $value;
    return true;
}
function get_option($name) { return $GLOBALS['options'][$name] ?? false; }
function delete_option($name) { unset($GLOBALS['options'][$name]); return true; }
function wp_schedule_single_event($time, $hook, $args) { return !$GLOBALS['schedule_fail']; }
function wp_clear_scheduled_hook($hook, $args) {}
function wp_cache_delete($name, $group) { $GLOBALS['cache_deleted'][] = $name; }
function wp_mail($to, $subject, $body) { $GLOBALS['mails'][] = compact('to', 'subject', 'body'); return !$GLOBALS['mail_fail']; }
function sanitize_email($value) { return trim($value); }
function sanitize_text_field($value) { return trim($value); }
function wp_unslash($value) { return $value; }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function wp_salt($scheme) { return 'synthetic-only-salt'; }
function check_ajax_referer($action, $field) { if (!$GLOBALS['nonce_valid']) throw new RuntimeException('Invalid nonce'); }
function get_transient($name) { return $GLOBALS['transients'][$name] ?? false; }
function set_transient($name, $value, $ttl) { if ($GLOBALS['throttle_fail']) return false; $GLOBALS['transients'][$name] = $value; return true; }
class RecoveryResponse extends RuntimeException {
    public $success, $data, $status;
    public function __construct($success, $data, $status) { $this->success = $success; $this->data = $data; $this->status = $status; }
}
function wp_send_json_success($data) { throw new RecoveryResponse(true, $data, 200); }
function wp_send_json_error($data, $status) { throw new RecoveryResponse(false, $data, $status); }
class WP_Error {
    private $code, $message;
    public function __construct($code, $message) { $this->code = $code; $this->message = $message; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
class RecoveryDatabase {
    public $options = 'fixture_options', $fail = false, $race = false;
    public function prepare($sql, ...$args) { return $args; }
    public function query($args) {
        if ($this->fail) return false;
        if ($this->race) { unset($GLOBALS['options'][$args[0]]); return 0; }
        if (!isset($GLOBALS['options'][$args[0]]) || serialize($GLOBALS['options'][$args[0]]) !== $args[1]) return 0;
        unset($GLOBALS['options'][$args[0]]);
        return 1;
    }
}
class ThemisDB_Order_Manager {
    public static $order;
    public static function get_order_by_number($number) { return $number === 'SYNTHETIC-1' ? self::$order : null; }
    public static function get_order($id) { return self::$order; }
}
class ThemisDB_License_Manager {
    public static $license;
    public static function get_license_by_order($id) { return self::$license; }
}
require dirname(__DIR__) . '/includes/class-access-recovery.php';
$recovery = new ThemisDB_Support_Access_Recovery();
$wpdb = new RecoveryDatabase();
$checks = $failures = 0;
function recovery_check($condition, $message) {
    global $checks, $failures;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
}
function reset_recovery() {
    global $options, $mails, $store_fail, $mail_fail, $schedule_fail, $wpdb, $transients, $throttle_fail, $nonce_valid;
    $options = $mails = $transients = array();
    $store_fail = $mail_fail = $schedule_fail = $throttle_fail = false;
    $nonce_valid = true;
    $wpdb->fail = $wpdb->race = false;
    ThemisDB_Order_Manager::$order = array('id' => 1, 'product_type' => 'database', 'status' => 'active', 'customer_email' => 'owner@example.invalid');
    ThemisDB_License_Manager::$license = array('id' => 2, 'license_key' => 'SYNTHETIC', 'license_status' => 'active',
        'expiry_date' => null, 'license_file_data' => array('license_key' => 'SYNTHETIC', 'signature' => 'synthetic-signature'));
}
function captured_token() {
    global $mails;
    preg_match('/token=([a-f0-9]{64})/', end($mails)['body'], $match);
    return $match[1];
}
if (in_array('--confirmation-fixture', $argv, true) || in_array('--download-fixture', $argv, true)) {
    reset_recovery();
    $recovery->issue('owner@example.invalid', 'SYNTHETIC-1');
    $token = captured_token();
    $post = in_array('--download-fixture', $argv, true);
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    $_GET = $_POST = array('token' => $token);
    $recovery->download();
}
foreach (array('success', 'wrong_email', 'unknown_order', 'pending', 'cancelled', 'merchandise', 'suspended', 'expired', 'invalid_expiry', 'missing_file', 'store', 'schedule', 'mail') as $case) {
    reset_recovery();
    if (in_array($case, array('pending', 'cancelled'), true)) ThemisDB_Order_Manager::$order['status'] = $case;
    if ($case === 'merchandise') ThemisDB_Order_Manager::$order['product_type'] = 'merchandise';
    if ($case === 'suspended') ThemisDB_License_Manager::$license['license_status'] = 'suspended';
    if ($case === 'expired') ThemisDB_License_Manager::$license['expiry_date'] = '2000-01-01';
    if ($case === 'invalid_expiry') ThemisDB_License_Manager::$license['expiry_date'] = 'invalid';
    if ($case === 'missing_file') ThemisDB_License_Manager::$license['license_file_data'] = null;
    $store_fail = $case === 'store'; $schedule_fail = $case === 'schedule'; $mail_fail = $case === 'mail';
    $result = $recovery->issue($case === 'wrong_email' ? 'other@example.invalid' : 'OWNER@example.invalid', $case === 'unknown_order' ? 'absent' : 'SYNTHETIC-1');
    recovery_check($case === 'success' ? $result === true : (in_array($case, array('store', 'schedule', 'mail'), true) ? is_wp_error($result) : $result === false), "$case issuance outcome");
    recovery_check(count($options) === ($case === 'success' ? 1 : 0), "$case leaves no usable token on failure");
    recovery_check(count($mails) === (in_array($case, array('success', 'mail'), true) ? 1 : 0), "$case sends only for matching eligible license");
}
foreach (array('normal', 'expired_token', 'address_changed', 'cancelled_order', 'revoked_license', 'expired_license', 'changed_license', 'invalid_file', 'write_error', 'race') as $case) {
    reset_recovery();
    $recovery->issue('owner@example.invalid', 'SYNTHETIC-1');
    $token = captured_token();
    $name = ThemisDB_Support_Access_Recovery::PREFIX . hash('sha256', $token);
    recovery_check(strpos(serialize($options), $token) === false, "$case stores no raw bearer token");
    recovery_check($mails[0]['to'] === 'owner@example.invalid', "$case delivers only to persisted address");
    $before = $options;
    recovery_check(!is_wp_error($recovery->redeem($token)), "$case GET preview can validate link");
    recovery_check($options === $before, "$case preview does not consume token");
    if ($case === 'expired_token') $options[$name]['expires'] = time() - 1;
    if ($case === 'address_changed') ThemisDB_Order_Manager::$order['customer_email'] = 'new@example.invalid';
    if ($case === 'cancelled_order') ThemisDB_Order_Manager::$order['status'] = 'cancelled';
    if ($case === 'revoked_license') ThemisDB_License_Manager::$license['license_status'] = 'cancelled';
    if ($case === 'expired_license') ThemisDB_License_Manager::$license['expiry_date'] = '2000-01-01';
    if ($case === 'changed_license') ThemisDB_License_Manager::$license['id'] = 3;
    if ($case === 'invalid_file') ThemisDB_License_Manager::$license['license_file_data']['signature'] = '';
    $wpdb->fail = $case === 'write_error'; $wpdb->race = $case === 'race';
    $result = $recovery->redeem($token, true);
    recovery_check($case === 'normal' ? !is_wp_error($result) : is_wp_error($result), "$case rechecks current entitlement and atomic consumption");
    if ($case === 'normal') {
        recovery_check(json_decode($result['content'], true) === ThemisDB_License_Manager::$license['license_file_data'], 'Download returns unchanged signed license');
        recovery_check(is_wp_error($recovery->redeem($token, true)), 'Replay cannot download again');
    }
}
reset_recovery();
foreach (array('', 'not-a-token', array('invalid'), str_repeat('f', 64)) as $invalid) {
    recovery_check(is_wp_error($recovery->redeem($invalid)), 'Invalid/unknown tokens fail explicitly');
}
foreach (array('valid', 'unknown', 'mail_failure', 'invalid_input', 'throttle_failure') as $case) {
    reset_recovery();
    $_POST = array('email' => 'owner@example.invalid', 'order_number' => $case === 'unknown' ? 'absent' : 'SYNTHETIC-1');
    if ($case === 'invalid_input') $_POST['email'] = array('invalid');
    $mail_fail = $case === 'mail_failure'; $throttle_fail = $case === 'throttle_failure';
    try { $recovery->request(); throw new RuntimeException('Missing JSON'); }
    catch (RecoveryResponse $response) {
        recovery_check($response->success === !in_array($case, array('invalid_input', 'throttle_failure'), true), "$case public request outcome");
        if ($case === 'valid') $generic = $response->data;
        if (in_array($case, array('unknown', 'mail_failure'), true)) recovery_check($response->data === $generic, "$case does not reveal account or delivery state");
    }
}
reset_recovery();
$_POST = array('email' => 'owner@example.invalid', 'order_number' => 'absent');
for ($i = 1; $i <= 6; $i++) {
    try { $recovery->request(); throw new RuntimeException('Missing JSON'); }
    catch (RecoveryResponse $response) { recovery_check($response->status === ($i <= 5 ? 200 : 429), "Request $i obeys throttle"); }
}
reset_recovery();
$nonce_valid = false;
try { $recovery->request(); recovery_check(false, 'Nonce required'); }
catch (RuntimeException $error) { recovery_check($error->getMessage() === 'Invalid nonce' && $mails === array(), 'Invalid nonce blocks issuance'); }
reset_recovery();
$recovery->issue('owner@example.invalid', 'SYNTHETIC-1');
$token = captured_token();
$name = array_key_first($options);
$nonce_valid = false;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array('token' => $token);
try { $recovery->download(); recovery_check(false, 'Download nonce is required'); }
catch (RuntimeException $error) { recovery_check($error->getMessage() === 'Invalid download nonce' && isset($options[$name]), 'Invalid POST nonce cannot consume download token'); }
reset_recovery();
$recovery->issue('owner@example.invalid', 'SYNTHETIC-1');
$token = captured_token();
$order_snapshot = ThemisDB_Order_Manager::$order;
$license_snapshot = ThemisDB_License_Manager::$license;
$_SESSION = array('unrelated_session' => 'preserve');
$recovery->redeem($token, true);
recovery_check(ThemisDB_Order_Manager::$order === $order_snapshot && ThemisDB_License_Manager::$license === $license_snapshot, 'Recovery never activates, reissues or changes order/license');
recovery_check($_SESSION === array('unrelated_session' => 'preserve'), 'Recovery does not authenticate or change session');
reset_recovery();
$recovery->issue('owner@example.invalid', 'SYNTHETIC-1');
$name = array_key_first($options);
$recovery->expire($name);
recovery_check($options === array(), 'Scheduled cleanup removes token record');
echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
