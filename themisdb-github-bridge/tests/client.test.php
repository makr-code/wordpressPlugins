<?php
/** Isolated GitHub client request regression. */
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('THEMISDB_GITHUB_BRIDGE_VERSION', 'test');
class WP_Error {
    public $code, $message;
    public function __construct($code, $message, $data = array()) { $this->code = $code; $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($key, $default = false) { return $default; }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_-]+/', '', (string) $value)); }
function esc_url_raw($value) { return $value; }
function wp_json_encode($value) { return json_encode($value); }
function wp_remote_retrieve_body($response) { return $response['body']; }
function wp_remote_retrieve_response_code($response) { return $response['status']; }
function wp_remote_retrieve_headers($response) { return array(); }
function wp_remote_request($url, $args) {
    $GLOBALS['github_request'] = array('url' => $url, 'args' => $args);
    return array('status' => 201, 'body' => json_encode(array(
        'number' => 42, 'html_url' => 'https://github.com/acme/repo/pull/42',
        'state' => 'open', 'head' => array('sha' => 'abc123'),
    )));
}
require dirname(__DIR__) . '/includes/class-github-client.php';
$checks = $failures = 0;
function client_check($condition, $message) {
    global $checks, $failures;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
}
$result = ThemisDB_GitHub_Client::create_pull_request(
    'acme/repo',
    'synthetic-token',
    'Support #7',
    "Closes #12\n\nFix checkout",
    'copilot/ticket-7',
    'main'
);
client_check(!is_wp_error($result), 'Pull request request succeeds');
client_check($result['pr_number'] === 42 && $result['head_sha'] === 'abc123', 'Pull request response is normalized');
client_check($GLOBALS['github_request']['url'] === 'https://api.github.com/repos/acme/repo/pulls', 'Pull request uses repository endpoint');
$payload = json_decode($GLOBALS['github_request']['args']['body'], true);
client_check($payload['head'] === 'copilot/ticket-7' && $payload['base'] === 'main', 'Pull request uses supplied branches');
client_check($GLOBALS['github_request']['args']['headers']['Authorization'] === 'Bearer synthetic-token', 'Pull request uses configured token');
client_check(is_wp_error(ThemisDB_GitHub_Client::create_pull_request('acme/repo', '', 'x', '', 'branch', 'main')), 'Missing token is rejected before request');
echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
