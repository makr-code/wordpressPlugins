<?php
/** Isolated support-ticket GitHub round-trip regression. */
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('ARRAY_A', 'ARRAY_A');
class WP_Error {
    public $code, $message;
    public function __construct($code, $message, $data = array()) { $this->code = $code; $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]+/', '', strtolower((string) $value)); }
function sanitize_email($value) { return trim((string) $value); }
function esc_url($value) { return (string) $value; }
function esc_url_raw($value) { return (string) $value; }
function wp_strip_all_tags($value) { return strip_tags((string) $value); }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function wp_json_encode($value) { return json_encode($value); }
function current_time($type) { return '2026-12-07 10:00:00'; }
function get_option($key, $default = false) {
    if ($key === 'themisdb_github_bridge_token') return 'token';
    if ($key === 'themisdb_github_bridge_enabled') return '1';
    return $default;
}
function error_log_bridge_stub($message) {}
class ThemisDB_SupportPortal_Ticket_Manager {
    public static $ticket = array('id' => 7);
    public static $messages = array();
    public static $fail_message = false;
    public static function get_ticket($id) { return self::$ticket; }
    public static function add_integration_message($id, $message, $external_ref = null) {
        if (self::$fail_message) return false;
        self::$messages[] = $message;
        return count(self::$messages);
    }
}
class ThemisDB_GitHub_Client {
    public static $step = 0;
    public static $round = 0;
    public static function get_repository_json($repository, $token, $endpoint, $query = array()) {
        self::$step++;
        if ($endpoint === 'issues/21') return array('state' => 'open');
        if ($endpoint === 'issues/21/comments' || $endpoint === 'issues/42/comments') {
            $id = $endpoint === 'issues/21/comments' ? 31 : 32;
            return array(array('id' => $id, 'body' => 'AI result ' . $id, 'html_url' => 'https://github.com/acme/repo/issues/' . $endpoint, 'user' => array('login' => 'copilot')));
        }
        if ($endpoint === 'pulls/42') return array('state' => 'closed', 'merged' => true, 'head' => array('sha' => 'deadbeef'));
        if ($endpoint === 'pulls/42/reviews') return array(array('id' => 51, 'state' => 'APPROVED', 'body' => 'Looks correct', 'user' => array('login' => 'reviewer')));
        if ($endpoint === 'pulls/42/files') return array(array('filename' => 'src/fix.php', 'patch' => "+safe\n-old", 'status' => 'modified'));
        return new WP_Error('unexpected_endpoint', $endpoint);
    }
}
class GitHubDatabaseDouble {
    public $prefix = 'wp_';
    public $link = array(
        'id' => 1, 'source_plugin' => 'themisdb-support-portal', 'source_type' => 'support_ticket',
        'source_id' => 7, 'repository' => 'acme/repo', 'issue_number' => 21, 'issue_url' => 'https://github.com/acme/repo/issues/21',
        'issue_state' => 'open', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/repo/pull/42',
        'pr_state' => 'open', 'last_comment_id' => 0, 'last_review_id' => 0, 'last_commit_sha' => '',
        'last_patch_hash' => '', 'last_synced_at' => null,
    );
    public $updates = 0, $fail_update = false;
    public function prepare($query, ...$args) { return $query; }
    public function get_row($query, $output = null) { return $this->link; }
    public function update($table, $data, $where) {
        $this->updates++;
        if ($this->fail_update) return false;
        $this->link = array_merge($this->link, $data);
        return 1;
    }
}
require dirname(__DIR__) . '/includes/class-github-bridge.php';
$bridge = (new ReflectionClass('ThemisDB_GitHub_Bridge'))->newInstanceWithoutConstructor();
$wpdb = new GitHubDatabaseDouble();
$checks = $failures = 0;
function sync_check($condition, $message) {
    global $checks, $failures;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
}
$result = $bridge->sync_support_ticket(7);
sync_check(!is_wp_error($result), 'GitHub sync completes');
sync_check($result['comments'] === 2 && $result['reviews'] === 1 && $result['patches'] === 1, 'Comments, AI review and patch are imported');
sync_check(count(ThemisDB_SupportPortal_Ticket_Manager::$messages) === 4, 'Every result becomes a ticket system message');
sync_check(strpos(ThemisDB_SupportPortal_Ticket_Manager::$messages[0], 'AI result') !== false, 'GitHub comment content reaches ticket');
sync_check(strpos(ThemisDB_SupportPortal_Ticket_Manager::$messages[3], 'src/fix.php') !== false, 'PR patch filenames reach ticket');
sync_check($wpdb->link['pr_state'] === 'merged' && $wpdb->link['last_commit_sha'] === 'deadbeef', 'PR state and head commit are persisted');
$build_body = new ReflectionMethod('ThemisDB_GitHub_Bridge', 'build_support_ticket_body');
$build_body->setAccessible(true);
$exported_body = $build_body->invoke($bridge, array(
    'id' => 7, 'subject' => 'Checkout fails', 'customer_email' => 'person@example.invalid',
    'license_key' => 'SECRET-LICENSE',
), array('message' => 'Private IP 10.0.0.1 and token sk_live_secret'));
sync_check(
    strpos($exported_body, 'person@example.invalid') === false &&
    strpos($exported_body, 'SECRET-LICENSE') === false &&
    strpos($exported_body, 'sk_live_secret') === false,
    'Customer contact, license and message details are not exported to GitHub'
);
$build_order_body = new ReflectionMethod('ThemisDB_GitHub_Bridge', 'build_order_ticket_body');
$build_order_body->setAccessible(true);
$order_body = $build_order_body->invoke($bridge, array(
    'id' => 9, 'subject' => 'Order checkout error', 'description' => 'Customer email person@example.invalid',
));
sync_check(strpos($order_body, 'person@example.invalid') === false, 'Order ticket messages are not exported to GitHub');
ThemisDB_SupportPortal_Ticket_Manager::$messages = array();
$second = $bridge->sync_support_ticket(7);
sync_check($second['comments'] === 0 && $second['reviews'] === 0 && $second['patches'] === 0, 'Imported GitHub activity is not duplicated');
$wpdb->link['last_comment_id'] = 0;
$wpdb->link['last_review_id'] = 0;
$wpdb->link['last_patch_hash'] = '';
$updates_before_failure = $wpdb->updates;
ThemisDB_SupportPortal_Ticket_Manager::$fail_message = true;
$message_failure = $bridge->sync_support_ticket(7);
sync_check(is_wp_error($message_failure) && $wpdb->updates === $updates_before_failure, 'Message import failure leaves sync cursors untouched');
ThemisDB_SupportPortal_Ticket_Manager::$fail_message = false;
$wpdb->fail_update = true;
$cursor_failure = $bridge->sync_support_ticket(7);
sync_check(is_wp_error($cursor_failure), 'Cursor persistence failure is reported');
$wpdb->fail_update = false;
echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
