<?php
if (PHP_SAPI !== 'cli' || !defined('THEMISDB_E2E_TEST_ENV') || THEMISDB_E2E_TEST_ENV !== true ||
    !defined('WP_HTTP_BLOCK_EXTERNAL') || WP_HTTP_BLOCK_EXTERNAL !== true ||
    wp_get_environment_type() !== 'local' || DB_HOST !== 'db' ||
    !has_filter('pre_wp_mail') || !get_option('themisdb_e2e_marker')) {
    WP_CLI::error('Refusing to inspect a non-isolated WordPress installation.');
}

$command = $args[0] ?? '';
if ($command === 'identity') {
    $previous = count(get_option('themisdb_e2e_mail_capture', array()));
    if (!wp_mail('e2e@example.invalid', 'E2E isolation check', 'Test only') ||
        count(get_option('themisdb_e2e_mail_capture', array())) !== $previous + 1) {
        WP_CLI::error('The E2E mail capture is not working.');
    }
    echo wp_json_encode(array('marker' => get_option('themisdb_e2e_marker'))) . PHP_EOL;
    return;
}

if ($command === 'customer-session-mode') {
    update_option('themisdb_support_customer_auth_mode', 'customer_session');
    echo wp_json_encode(array('mode' => get_option('themisdb_support_customer_auth_mode'))) . PHP_EOL;
    return;
}

if ($command === 'query-policy') {
    $instance = class_exists('ThemisDB_Query_Playground')
        ? ThemisDB_Query_Playground::get_instance()
        : null;
    if (!$instance) {
        echo wp_json_encode(array('available' => false)) . PHP_EOL;
        return;
    }
    $method = new ReflectionMethod($instance, 'is_write_query');
    $method->setAccessible(true);
    echo wp_json_encode(array(
        'available' => true,
        'select' => $method->invoke($instance, 'SELECT * FROM users'),
        'match' => $method->invoke($instance, 'MATCH (n) RETURN n LIMIT 10'),
        'commented_delete' => $method->invoke($instance, '/* note */ DELETE FROM users'),
        'cte_update' => $method->invoke($instance, 'WITH changed AS (UPDATE users RETURNING id) SELECT id FROM changed'),
        'multi_statement' => $method->invoke($instance, 'SELECT 1; DROP TABLE users'),
        'call' => $method->invoke($instance, 'CALL dangerousProcedure()'),
    )) . PHP_EOL;
    return;
}

if ($command === 'quality-count') {
    $post_id = (int) ($args[1] ?? 0);
    $post = get_post($post_id);
    if (!$post || $post->post_name !== 'products') {
        WP_CLI::error('Synthetic products page not found.');
    }
    echo wp_json_encode(array(
        'count' => (int) get_post_meta($post_id, 'tv3_uf_count', true),
    )) . PHP_EOL;
    return;
}

if ($command === 'gallery-policy') {
    if (!class_exists('ThemisDB_Gallery_Media_Handler')) {
        echo wp_json_encode(array('available' => false)) . PHP_EOL;
        return;
    }
    $allowed = ThemisDB_Gallery_Media_Handler::register_import_result(array(
        'source' => 'Unsplash',
        'url' => 'https://images.unsplash.com/e2e-synthetic.jpg',
        'title' => 'Synthetic image',
    ));
    $blocked = ThemisDB_Gallery_Media_Handler::register_import_result(array(
        'source' => 'Unsplash',
        'url' => 'http://127.0.0.1/private.jpg',
        'title' => 'Blocked image',
    ));
    $method = new ReflectionMethod('ThemisDB_Gallery_Media_Handler', 'consume_import_result');
    $method->setAccessible(true);
    $first = is_array($allowed) ? $method->invoke(null, $allowed['result_id']) : false;
    $second = is_array($allowed) ? $method->invoke(null, $allowed['result_id']) : false;
    echo wp_json_encode(array(
        'available' => true,
        'blocked' => false === $blocked,
        'first_use' => is_array($first),
        'second_use_rejected' => is_wp_error($second),
    )) . PHP_EOL;
    return;
}

if ($command === 'ticket') {
    $ticket = ThemisDB_SupportPortal_Ticket_Manager::get_ticket((int) ($args[1] ?? 0));
    if (!$ticket || $ticket['customer_email'] !== 'customer@example.invalid' ||
        $ticket['subject'] !== 'E2E synthetic support ticket') {
        WP_CLI::error('Synthetic support ticket not found.');
    }
    echo wp_json_encode(array('ticket_number' => $ticket['ticket_number'])) . PHP_EOL;
    return;
}

if ($command === 'close-session-ticket') {
    $ticket_id = (int) ($args[1] ?? 0);
    $ticket = ThemisDB_SupportPortal_Ticket_Manager::get_ticket($ticket_id);
    if (!$ticket || $ticket['customer_email'] !== 'customer@example.invalid' ||
        $ticket['subject'] !== 'E2E session customer A ticket') {
        WP_CLI::error('Synthetic customer-session ticket not found.');
    }
    if (!ThemisDB_SupportPortal_Ticket_Manager::update_ticket($ticket_id, array('status' => 'closed'))) {
        WP_CLI::error('Synthetic ticket could not be closed.');
    }
    echo wp_json_encode(array('status' => ThemisDB_SupportPortal_Ticket_Manager::get_ticket($ticket_id)['status'])) . PHP_EOL;
    return;
}

$order_id = isset($args[1]) ? (int) $args[1] : 0;
$order = $order_id ? ThemisDB_Order_Manager::get_order($order_id) : null;
if (!$order || !in_array($order['customer_email'], array('customer@example.invalid', 'customer-b@example.invalid'), true)) {
    WP_CLI::error('Synthetic test order not found.');
}
$payments = ThemisDB_Payment_Manager::get_payments_by_order($order_id);
if (count($payments) !== 1) {
    WP_CLI::error('Expected exactly one payment for the synthetic order.');
}
$payment = $payments[0];
$license = ThemisDB_License_Manager::get_license_by_contract($payment['contract_id']);
if (!$license) {
    WP_CLI::error('Synthetic order license not found.');
}
if ($command === 'documents') {
    $contract = ThemisDB_Contract_Manager::get_contract((int) $payment['contract_id']);
    if (!$contract || (int) $contract['order_id'] !== $order_id) {
        WP_CLI::error('Synthetic order contract not found.');
    }
    $messages = array();
    foreach (get_option('themisdb_e2e_mail_capture', array()) as $mail) {
        if ($mail['to'] === 'customer@example.invalid' &&
            (strpos($mail['subject'], $order['order_number']) !== false ||
             strpos($mail['subject'], $contract['contract_number']) !== false)) {
            $messages[] = $mail;
        }
    }
    echo wp_json_encode(array(
        'order_number' => $order['order_number'],
        'contract_number' => $contract['contract_number'],
        'invoice_number' => ThemisDB_Document_Renderer::generate_invoice_number($order),
        'messages' => $messages,
    )) . PHP_EOL;
    return;
}
if ($command === 'license-mail') {
    foreach (get_option('themisdb_e2e_mail_capture', array()) as $mail) {
        if ($mail['to'] === 'customer@example.invalid' &&
            strpos($mail['subject'], (string) $license['license_key']) !== false) {
            echo wp_json_encode($mail) . PHP_EOL;
            return;
        }
    }
    WP_CLI::error('Synthetic license email not found.');
}
if ($command === 'verify' || $command === 'verify-again') {
    $expected_status = $command === 'verify' ? 'pending' : 'verified';
    $expected_license = $command === 'verify' ? 'pending' : 'active';
    if ($payment['payment_status'] !== $expected_status || $license['license_status'] !== $expected_license) {
        WP_CLI::error('Unexpected payment or license status before verification.');
    }
    wp_set_current_user(get_user_by('login', 'e2e-admin')->ID);
    if (!ThemisDB_Payment_Manager::verify_payment($payment['id'])) {
        WP_CLI::error('Synthetic payment verification failed.');
    }
    $payment = ThemisDB_Payment_Manager::get_payment($payment['id']);
    $license = ThemisDB_License_Manager::get_license($license['id']);
    $order = ThemisDB_Order_Manager::get_order($order_id);
}
if ($command === 'suspend') {
    if (!ThemisDB_License_Manager::suspend_license($license['id'], 'Synthetic E2E suspension')) {
        WP_CLI::error('Synthetic license suspension failed.');
    }
    echo wp_json_encode(array('status' => ThemisDB_License_Manager::get_license($license['id'])['license_status'])) . PHP_EOL;
    return;
}
if ($command === 'recovery') {
    $messages = get_option('themisdb_e2e_mail_capture', array());
    foreach (array_reverse($messages) as $mail) {
        if ($mail['to'] === 'customer@example.invalid' &&
            preg_match('~https?://[^\s]+admin-post\.php\?action=themisdb_license_recovery&token=[a-f0-9]{64}~', $mail['message'], $match)) {
            echo wp_json_encode(array('url' => $match[0])) . PHP_EOL;
            return;
        }
    }
    WP_CLI::error('Synthetic recovery email not found.');
}
if (!in_array($command, array('order', 'verify', 'verify-again'), true)) {
    WP_CLI::error('Unknown E2E inspection command.');
}
echo wp_json_encode(array(
    'order_status' => $order['status'],
    'payment_status' => $payment['payment_status'],
    'payment_method' => $payment['payment_method'],
    'amount' => $payment['amount'],
    'license_status' => $license['license_status'],
    'license_file' => $license['license_file_data'],
    'mail_count' => count(get_option('themisdb_e2e_mail_capture', array())),
)) . PHP_EOL;
