<?php
/** Real cart mutations against in-memory persistence; no WordPress writes. */
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
function check_ajax_referer($action, $field) {}
function sanitize_key($value) { return strtolower($value); }
function sanitize_text_field($value) { return trim($value); }
function __($value, $domain) { return $value; }
class CartResponse extends RuntimeException {
    public $success, $data;
    public function __construct($success, $data) { $this->success = $success; $this->data = $data; }
}
function wp_send_json_success($data) { throw new CartResponse(true, $data); }
function wp_send_json_error($data) { throw new CartResponse(false, $data); }
class ThemisDB_Order_Manager {
    public static $order, $fail = false, $deleted = 0, $updates = 0;
    public static function get_order($id) { return self::$order; }
    public static function update_order($id, $data) {
        self::$updates++;
        if (self::$fail) return false;
        self::$order = array_merge(self::$order, $data);
        return true;
    }
    public static function delete_order($id) {
        self::$deleted++;
        if (self::$fail) return false;
        self::$order = null;
        return true;
    }
    public static function calculate_total($edition, $modules, $training) { return 100 + count($modules) * 20 + count($training) * 30; }
}
require dirname(__DIR__) . '/includes/class-shortcodes.php';
$shortcodes = (new ReflectionClass('ThemisDB_Order_Shortcodes'))->newInstanceWithoutConstructor();
$checks = $failures = 0;
$messages = array();
function cart_check($condition, $message) {
    global $checks, $failures, $messages;
    $checks++;
    $failures += $condition ? 0 : 1;
    $messages[] = ($condition ? 'PASS ' : 'FAIL ') . $message;
}
session_start();
foreach (array('module', 'training') as $type) {
    foreach (array('success', 'save_failure', 'closed') as $case) {
        $_SESSION['themisdb_order_id'] = 2;
        $_POST = array('item_type' => $type, 'item_code' => 'synthetic');
        ThemisDB_Order_Manager::$order = array('id' => 2, 'status' => $case === 'closed' ? 'active' : 'draft',
            'product_edition' => 'enterprise', 'modules' => array('synthetic'), 'training_modules' => array('synthetic'), 'total_amount' => 150);
        ThemisDB_Order_Manager::$fail = $case === 'save_failure';
        ThemisDB_Order_Manager::$updates = 0;
        try { $shortcodes->ajax_cart_remove_item(); throw new RuntimeException('Missing JSON'); }
        catch (CartResponse $response) { cart_check($response->success === ($case === 'success'), "$type/$case truthful outcome"); }
        $key = $type === 'module' ? 'modules' : 'training_modules';
        cart_check(ThemisDB_Order_Manager::$order[$key] === ($case === 'success' ? array() : array('synthetic')), "$type/$case selection matches persisted result");
        cart_check(ThemisDB_Order_Manager::$order['total_amount'] === ($case === 'success' ? ($type === 'module' ? 130 : 120) : 150), "$type/$case selection and price stay together");
        cart_check(ThemisDB_Order_Manager::$updates === ($case === 'closed' ? 0 : 1), "$type/$case uses a single checked save");
    }
}
foreach (array('draft', 'pending', 'active') as $status) {
    foreach (array(false, true) as $fail) {
        $_SESSION['themisdb_order_id'] = 2;
        ThemisDB_Order_Manager::$order = array('id' => 2, 'status' => $status);
        ThemisDB_Order_Manager::$deleted = 0;
        ThemisDB_Order_Manager::$fail = $fail;
        $success = $status !== 'draft' || !$fail;
        try { $shortcodes->ajax_cart_clear(); throw new RuntimeException('Missing JSON'); }
        catch (CartResponse $response) { cart_check($response->success === $success, "$status/$fail clear reports actual outcome"); }
        cart_check(isset($_SESSION['themisdb_order_id']) !== $success, "$status/$fail clear preserves session on failure");
        cart_check(ThemisDB_Order_Manager::$deleted === ($status === 'draft' ? 1 : 0), "$status/$fail clear never deletes submitted business records");
    }
}
session_destroy();
echo implode(PHP_EOL, $messages), PHP_EOL, "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
