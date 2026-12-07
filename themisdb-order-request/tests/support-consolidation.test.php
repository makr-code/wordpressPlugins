<?php
/** Regression proving Support and Order retain separate ticket owners. */
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
require dirname(__DIR__) . '/includes/class-support-ticket-manager.php';
$source = file(__FILE__ === '' ? '' : dirname(__DIR__) . '/includes/class-support-ticket-manager.php');
function separation_method_source($method, $source) {
    $reflection = new ReflectionMethod('ThemisDB_Order_Support_Ticket_Manager', $method);
    return implode("\n", array_slice(
        $source,
        $reflection->getStartLine() - 1,
        $reflection->getEndLine() - $reflection->getStartLine() + 1
    ));
}
$checks = $failures = 0;
function separation_check($condition, $message) {
    global $checks, $failures;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
}
$create = separation_method_source('create_ticket', $source);
$read = separation_method_source('get_ticket', $source);
$list = separation_method_source('get_tickets', $source);
$issue = separation_method_source('create_github_issue_for_ticket', $source);
$sync = separation_method_source('refresh_github_issue_status', $source);
separation_check(strpos($create, 'ThemisDB_SupportPortal_Ticket_Manager') === false, 'Order ticket creation remains owned by the Order plugin');
separation_check(strpos($read, 'ThemisDB_SupportPortal_Ticket_Manager') === false, 'Order ticket reads remain independent');
separation_check(strpos($list, 'ThemisDB_SupportPortal_Ticket_Manager') === false, 'Order ticket lists remain independent');
separation_check(strpos($issue, 'create_order_support_issue') !== false, 'Order tickets use the order-specific bridge source');
separation_check(strpos($sync, 'sync_order_ticket') !== false, 'Order result sync uses the order-specific bridge source');
$order_main = file_get_contents(dirname(__DIR__) . '/themisdb-order-request.php');
separation_check(strpos($order_main, "wp_clear_scheduled_hook('themisdb_support_github_status_refresh')") === false, 'Order lifecycle never clears another GitHub support cron contract');
echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
