<?php
/** Execute real checkout submission against synthetic in-memory collaborators. */
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
function check_ajax_referer($action, $field) {}
function sanitize_key($value) { return strtolower($value); }
function sanitize_text_field($value) { return trim($value); }
function wp_unslash($value) { return $value; }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function __($value, $domain) { return $value; }
function get_option($key, $default = false) { return $key === 'themisdb_order_legal_compliance' ? '1' : $default; }
function current_time($format) { return '2026-10-29 12:00:00'; }
function do_action($action, ...$args) { $GLOBALS['checkout_events'][] = $action; }
class CheckoutResponse extends RuntimeException {
    public $success, $data;
    public function __construct($success, $data) { $this->success = $success; $this->data = $data; }
}
function wp_send_json_success($data) { throw new CheckoutResponse(true, $data); }
function wp_send_json_error($data) { throw new CheckoutResponse(false, $data); }
class ThemisDB_Order_Manager {
    public static $order;
    public static $fail_status = false;
    public static $updates = 0, $fail_update = 0, $reprices = 0, $fail_reprice = false;
    public static $saved_data = array();
    public static function update_order($id, $data) {
        self::$updates++;
        if (self::$updates === self::$fail_update) { return false; }
        self::$saved_data[] = $data;
        self::$order = array_merge(self::$order, $data);
        return true;
    }
    public static function get_order($id) { return self::$order; }
    public static function get_product_by_edition($edition) {
        return $edition === 'demo' ? array('id' => 1, 'product_type' => 'database') : null;
    }
    public static function reprice_order_from_catalog($id) {
        self::$reprices++;
        if (self::$fail_reprice) { return false; }
        self::$order['total_amount'] = 220;
        return 220;
    }
    public static function set_order_status($id, $status) { if (self::$fail_status) return false; self::$order['status'] = $status; return true; }
    public static function get_order_items($id) { return array(array('total_price' => 220)); }
    public static function reserve_inventory_for_order($id) { return true; }
}
class ThemisDB_Email_Handler {
    public static $sent = array(), $failure = '';
    public static function send_order_confirmation($id) { self::$sent[] = 'confirmation'; }
    public static function send_invoice_email($id) {
        self::$sent[] = 'invoice';
        if (self::$failure === 'exception') throw new RuntimeException('Synthetic invoice failure');
        return self::$failure !== 'false';
    }
    public static function send_contract_email($id) { self::$sent[] = 'contract'; }
}
class ThemisDB_Contract_Manager {
    public static $fail = false;
    public static function ensure_contract_for_order($id, $options) { return self::$fail ? array('success' => false) : array('success' => true, 'contract_id' => 3); }
}
class ThemisDB_License_Manager {
    public static $created = 0, $fail = false;
    public static function get_license_by_contract($id) { return self::$created ? array('id' => 11) : null; }
    public static function create_license($data) { if (self::$fail) return false; self::$created++; return 11; }
}
class ThemisDB_Payment_Manager {
    public static $created = array();
    public static $verified = 0;
    public static $fail = false;
    public static function create_payment($data) {
        if (self::$fail) return false;
        self::$created[] = array_merge($data, array('id' => 12, 'payment_status' => 'pending'));
        return 12;
    }
    public static function get_payments_by_order($id) { return self::$created; }
    public static function verify_payment($id) { self::$verified++; return true; }
}
require dirname(__DIR__) . '/includes/class-payment-providers.php';
require dirname(__DIR__) . '/includes/class-shortcodes.php';
$shortcodes = (new ReflectionClass('ThemisDB_Order_Shortcodes'))->newInstanceWithoutConstructor();
$checks = $failures = 0;
function checkout_check($condition, $message) {
    global $checks, $failures;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
}
session_start();
foreach (array('database', 'merchandise') as $type) {
    foreach (array('bank_transfer') as $method) {
        ThemisDB_Order_Manager::$order = array(
            'id' => 2, 'order_number' => 'SYNTHETIC-ONLY', 'customer_id' => 9,
            'customer_type' => 'consumer', 'customer_name' => 'Synthetic', 'customer_email' => 'synthetic@example.invalid',
            'billing_name' => 'Synthetic', 'billing_address_line1' => 'Teststrasse 1',
            'billing_postal_code' => '12345', 'billing_city' => 'Test', 'billing_country' => 'DE',
            'legal_terms_accepted' => 1, 'legal_privacy_accepted' => 1, 'legal_withdrawal_acknowledged' => 1,
            'legal_withdrawal_waiver' => 1, 'legal_accepted_at' => '2026-10-29 12:00:00',
            'payment_method' => $method, 'product_type' => $type, 'product_edition' => 'demo',
            'total_amount' => 220, 'currency' => 'EUR', 'status' => 'draft',
        );
        $_SESSION['themisdb_order_id'] = 2;
        $_POST = array('payment_method' => $method);
        $checkout_events = array();
        ThemisDB_Payment_Manager::$created = array();
        ThemisDB_Payment_Manager::$verified = ThemisDB_License_Manager::$created = 0;
        ThemisDB_Order_Manager::$reprices = 0;
        try {
            $shortcodes->ajax_submit_order();
            throw new RuntimeException('Checkout did not return JSON');
        } catch (CheckoutResponse $response) {
            checkout_check($response->success, "$type/$method submits successfully");
        }
        checkout_check(count(ThemisDB_Payment_Manager::$created) === 1, "$type/$method creates one payment");
        checkout_check(ThemisDB_Payment_Manager::$created[0]['payment_status'] === 'pending', "$type/$method remains unpaid");
        checkout_check(ThemisDB_Payment_Manager::$verified === 0, "$type/$method never verifies without payment evidence");
        checkout_check(ThemisDB_Order_Manager::$order['status'] === 'pending', "$type/$method order remains pending");
        checkout_check(ThemisDB_Order_Manager::$reprices === 1, "$type/$method reprices from the catalog once before payment");
        checkout_check(ThemisDB_License_Manager::$created === ($type === 'database' ? 1 : 0), "$type/$method keeps license and merchandise paths separate");
        checkout_check(!isset($_SESSION['themisdb_order_id']), "$type/$method clears completed cart session");
        checkout_check($checkout_events === array('themisdb_order_submitted'), "$type/$method emits submission, not payment events");
    }
}
$valid_order = ThemisDB_Order_Manager::$order;
foreach (array('database', 'merchandise') as $type) {
    foreach (array('legal_failure', 'status_failure', 'payment_failure', 'contract_failure', 'license_failure', 'payment_mismatch', 'closed') as $case) {
        if ($type === 'merchandise' && in_array($case, array('contract_failure', 'license_failure'), true)) continue;
        ThemisDB_Order_Manager::$order = array_merge($valid_order, array(
            'product_type' => $type, 'status' => $case === 'closed' ? 'active' : 'draft',
            'payment_method' => 'bank_transfer', 'legal_accepted_at' => $case === 'legal_failure' ? '' : '2026-10-29 12:00:00',
        ));
        ThemisDB_Order_Manager::$updates = 0;
        ThemisDB_Order_Manager::$fail_update = $case === 'legal_failure' ? 1 : 0;
        ThemisDB_Order_Manager::$fail_status = $case === 'status_failure';
        ThemisDB_Contract_Manager::$fail = $case === 'contract_failure';
        ThemisDB_Payment_Manager::$fail = $case === 'payment_failure';
        ThemisDB_License_Manager::$fail = $case === 'license_failure';
        ThemisDB_Payment_Manager::$created = $case === 'payment_mismatch' ? array(array(
            'id' => 12, 'payment_method' => 'bank_transfer', 'payment_status' => 'pending',
            'amount' => 221, 'currency' => 'EUR', 'contract_id' => $type === 'database' ? 3 : null,
        )) : array();
        ThemisDB_Email_Handler::$sent = $checkout_events = array();
        ThemisDB_License_Manager::$created = 0;
        $_SESSION['themisdb_order_id'] = 2;
        $_POST = array('payment_method' => 'bank_transfer');
        try {
            $shortcodes->ajax_submit_order();
            throw new RuntimeException('Checkout did not return JSON');
        } catch (CheckoutResponse $response) {
            checkout_check(!$response->success, "$type/$case never reports false success");
            checkout_check(!empty($response->data['message']) && !isset($response->data['order_number']), "$type/$case returns explicit error, not success payload");
        }
        checkout_check(isset($_SESSION['themisdb_order_id']), "$type/$case preserves session for reconciliation/retry");
        checkout_check($checkout_events === array(), "$type/$case emits no successful submission");
        checkout_check(ThemisDB_Email_Handler::$sent === array(), "$type/$case sends no premature confirmation/invoice");
        checkout_check(ThemisDB_License_Manager::$created === 0, "$type/$case does not create downstream license");
        if (in_array($case, array('legal_failure', 'status_failure', 'contract_failure'), true)) {
            checkout_check(ThemisDB_Payment_Manager::$created === array(), "$type/$case creates no payment");
        }
        if (in_array($case, array('payment_failure', 'contract_failure', 'license_failure'), true)) {
            ThemisDB_Payment_Manager::$fail = ThemisDB_Contract_Manager::$fail = ThemisDB_License_Manager::$fail = false;
            try {
                $shortcodes->ajax_submit_order();
                throw new RuntimeException('Retry did not return JSON');
            } catch (CheckoutResponse $response) {
                checkout_check($response->success, "$type/$case retry completes");
            }
            checkout_check(count(ThemisDB_Payment_Manager::$created) === 1, "$type/$case retry keeps one payment");
            checkout_check(ThemisDB_Payment_Manager::$created[0]['payment_method'] === 'bank_transfer', "$type/$case retry keeps the selected method");
            checkout_check(ThemisDB_Email_Handler::$sent === ($type === 'database' ? array('contract', 'invoice', 'confirmation') : array('invoice', 'confirmation')), "$type/$case retry sends completion mail once");
        }
    }
}
ThemisDB_Order_Manager::$fail_update = 0;
ThemisDB_Order_Manager::$fail_status = false;
ThemisDB_Order_Manager::$fail_reprice = false;
foreach (array('amount', 'currency', 'contract_id', 'payment_status', 'multiple') as $mismatch) {
    ThemisDB_Order_Manager::$order = array_merge($valid_order, array('status' => 'pending', 'product_type' => 'database', 'payment_method' => 'bank_transfer'));
    $payment = array('id' => 12, 'payment_method' => 'bank_transfer', 'payment_status' => 'pending', 'amount' => 220, 'currency' => 'EUR', 'contract_id' => 3);
    if ($mismatch !== 'multiple') {
        $payment[$mismatch] = array('amount' => 221, 'currency' => 'USD', 'contract_id' => 8, 'payment_status' => 'verified')[$mismatch];
    }
    ThemisDB_Payment_Manager::$created = $mismatch === 'multiple' ? array($payment, $payment) : array($payment);
    ThemisDB_Email_Handler::$sent = $checkout_events = array();
    $_SESSION['themisdb_order_id'] = 2;
    $_POST = array('payment_method' => 'bank_transfer');
    try { $shortcodes->ajax_submit_order(); throw new RuntimeException('Missing JSON'); }
    catch (CheckoutResponse $response) { checkout_check(!$response->success, "$mismatch payment mismatch blocks completion"); }
    checkout_check(count(ThemisDB_Payment_Manager::$created) === ($mismatch === 'multiple' ? 2 : 1), "$mismatch does not duplicate or rewrite payments");
    checkout_check(ThemisDB_Email_Handler::$sent === array() && $checkout_events === array(), "$mismatch sends no success notifications");
}
foreach (array('false', 'exception') as $mail_failure) {
    ThemisDB_Order_Manager::$order = array_merge($valid_order, array('status' => 'draft', 'product_type' => 'database'));
    ThemisDB_Payment_Manager::$created = array();
    ThemisDB_Email_Handler::$sent = $checkout_events = array();
    ThemisDB_Email_Handler::$failure = $mail_failure;
    ThemisDB_License_Manager::$created = 0;
    $_SESSION['themisdb_order_id'] = 2;
    $_POST = array('payment_method' => ThemisDB_Order_Manager::$order['payment_method']);
    try { $shortcodes->ajax_submit_order(); throw new RuntimeException('Missing JSON'); }
    catch (CheckoutResponse $response) {
        checkout_check($response->success && !empty($response->data['order_number']), "$mail_failure notification failure does not resubmit a saved order");
        checkout_check(strpos($response->data['message'], 'E-Mail') !== false, "$mail_failure notification failure is visible to customer");
    }
    checkout_check(!isset($_SESSION['themisdb_order_id']) && count(ThemisDB_Payment_Manager::$created) === 1, "$mail_failure preserves completed payment and clears cart");
    checkout_check($checkout_events === array('themisdb_order_submitted'), "$mail_failure emits one completed submission");
}
ThemisDB_Email_Handler::$failure = '';
foreach (array('success', 'data_failure', 'progress_failure', 'missing_legal') as $case) {
    $_SESSION['themisdb_order_id'] = 2;
    $_POST = array('step' => 4, 'flow_mode' => 'express', 'data' => array(
        'customer_name' => 'Synthetic', 'customer_email' => 'synthetic@example.invalid',
        'billing_name' => 'Synthetic', 'billing_address_line1' => 'Teststrasse 1',
        'billing_postal_code' => '12345', 'billing_city' => 'Test', 'billing_country' => 'DE',
        'legal_terms_accepted' => 1, 'legal_privacy_accepted' => 1, 'legal_withdrawal_acknowledged' => $case === 'missing_legal' ? '' : 1,
    ));
    ThemisDB_Order_Manager::$order = array('id' => 2, 'step' => 4);
    ThemisDB_Order_Manager::$updates = 0;
    ThemisDB_Order_Manager::$fail_update = $case === 'data_failure' ? 1 : ($case === 'progress_failure' ? 2 : 0);
    try {
        $shortcodes->ajax_save_order_step();
        throw new RuntimeException('Step save did not return JSON');
    } catch (CheckoutResponse $response) {
        checkout_check($response->success === ($case === 'success'), "$case truthfully reports customer-step persistence");
    }
    checkout_check(ThemisDB_Order_Manager::$order['step'] === ($case === 'success' ? 5 : 4), "$case only advances successfully saved checkout data");
    if ($case === 'missing_legal') {
        checkout_check(ThemisDB_Order_Manager::$updates === 0, 'Missing consumer consent never reaches persistence');
    }
}
foreach (array(
    array('total_amount', -1),
    array('currency', 'USD'),
    array('product_type', 'merchandise'),
    array('status', 'confirmed'),
    array('shipping_cost', -100),
    array('tracking_number', 'FORGED'),
) as $forged_field) {
    $_SESSION['themisdb_order_id'] = 2;
    $_POST = array('step' => 1, 'flow_mode' => 'default', 'data' => array(
        'product_edition' => 'demo',
        $forged_field[0] => $forged_field[1],
    ));
    ThemisDB_Order_Manager::$order = array(
        'id' => 2, 'status' => 'draft', 'product_edition' => 'demo', 'modules' => array(),
        'training_modules' => array(), 'total_amount' => 220, 'currency' => 'EUR',
        'product_type' => 'database',
    );
    ThemisDB_Order_Manager::$updates = 0;
    ThemisDB_Order_Manager::$fail_update = 0;
    ThemisDB_Order_Manager::$saved_data = array();
    try {
        $shortcodes->ajax_save_order_step();
        throw new RuntimeException('Forged step save did not return JSON');
    } catch (CheckoutResponse $response) {
        checkout_check($response->success, "{$forged_field[0]} cannot break normal selection persistence");
    }
    checkout_check(
        !isset(ThemisDB_Order_Manager::$saved_data[0][$forged_field[0]]) || $forged_field[0] === 'product_type',
        "{$forged_field[0]} is excluded from the public checkout DTO"
    );
    checkout_check(
        ThemisDB_Order_Manager::$order['product_type'] === 'database',
        "{$forged_field[0]} cannot override catalog product type"
    );
}
foreach (array('stripe', 'paypal', 'credit_card', 'sparkasse', 'wero', 'invalid') as $method) {
    $_SESSION['themisdb_order_id'] = 2;
    $_POST = array('payment_method' => $method);
    ThemisDB_Payment_Manager::$created = array();
    try { $shortcodes->ajax_submit_order(); throw new RuntimeException('Missing JSON'); }
    catch (CheckoutResponse $response) { checkout_check(!$response->success, "$method cannot bypass planned-method gate"); }
    checkout_check(ThemisDB_Payment_Manager::$created === array() && isset($_SESSION['themisdb_order_id']), "$method creates no payment and preserves cart");
}
session_destroy();
echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
