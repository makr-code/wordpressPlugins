<?php
/** Isolated read-only query classification regression tests. */
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
function plugin_dir_path($file) { return dirname($file) . DIRECTORY_SEPARATOR; }
function plugin_dir_url($file) { return 'https://example.invalid/'; }
function get_option($key, $default = false) { return $default; }
function add_action() {}
function add_filter() {}
function apply_filters($hook, $value) { return $value; }
function add_shortcode() {}
function register_activation_hook() {}
function register_deactivation_hook() {}
function plugin_basename($file) { return basename($file); }
require dirname(__DIR__) . '/themisdb-query-playground.php';

$plugin = (new ReflectionClass('ThemisDB_Query_Playground'))->newInstanceWithoutConstructor();
$method = new ReflectionMethod($plugin, 'is_write_query');
$method->setAccessible(true);
$cases = array(
    "SELECT 'UPDATE users SET admin = 1' AS example" => false,
    "SELECT \"DROP TABLE audit\" AS message" => false,
    "SELECT * FROM items -- DELETE FROM audit\nWHERE id = 1" => false,
    "SELECT * FROM items /* INSERT INTO audit */ WHERE id = 1" => false,
    "SHOW TABLES" => false,
    "EXPLAIN SELECT * FROM items" => false,
    "MATCH (n) RETURN n" => false,
    "WITH source AS (SELECT * FROM items) SELECT * FROM source" => false,
    "UPDATE items SET active = 1" => true,
    "/* SELECT */ DELETE FROM items" => true,
    "SELECT * FROM items; DROP TABLE items" => true,
    "WITH source AS (DELETE FROM items RETURNING id) SELECT * FROM source" => true,
    "EXPLAIN DELETE FROM items" => true,
    "-- only a comment" => true,
);
$checks = $failures = 0;
foreach ($cases as $query => $expected) {
    $actual = $method->invoke($plugin, $query);
    $condition = $actual === $expected;
    $checks++;
    $failures += $condition ? 0 : 1;
    echo ($condition ? 'PASS ' : 'FAIL ') . str_replace("\n", '\\n', $query) . PHP_EOL;
}
echo "$checks checks; $failures failures.\n";
exit($failures ? 1 : 0);
