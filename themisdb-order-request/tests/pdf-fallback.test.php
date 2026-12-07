<?php
define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
function wp_strip_all_tags($text) { return strip_tags($text); }
require dirname(__DIR__) . '/includes/class-pdf-generator.php';

$fallback = new ReflectionMethod('ThemisDB_PDF_Generator', 'fallback_pdf');
$fallback->setAccessible(true);
$failures = 0;
foreach (array(1 => 1, 52 => 1, 53 => 2, 105 => 3) as $line_count => $page_count) {
    $lines = array();
    for ($i = 1; $i <= $line_count; $i++) {
        $lines[] = 'Line ' . $i;
    }
    $pdf = $fallback->invoke(null, implode("\n", $lines), 'test');
    $ok = strpos($pdf, '/Count ' . $page_count . ' >>') !== false
        && strpos($pdf, '(Line ' . $line_count . ') Tj') !== false
        && substr($pdf, -5) === '%%EOF';
    echo ($ok ? 'PASS ' : 'FAIL ') . "$line_count lines produce $page_count complete page(s)\n";
    $failures += $ok ? 0 : 1;
}
exit($failures ? 1 : 0);
