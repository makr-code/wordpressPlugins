<?php
/**
 * Fail when WordPress Coding Standards diagnostics exceed the recorded debt.
 */
$root = dirname(__DIR__);
$report_file = tempnam(sys_get_temp_dir(), 'themisdb-phpcs-');
if ($report_file === false) {
    fwrite(STDERR, "Cannot create the PHPCS report file.\n");
    exit(2);
}

$command = array(
    PHP_BINARY, '-d', 'memory_limit=512M', $root . '/vendor/bin/phpcs',
    '--standard=WordPress', '--extensions=php',
    '--exclude=Generic.Files.LineEndings',
    '--report=json', '--report-file=' . $report_file,
    $root . '/themisdb-support-portal/includes',
    $root . '/themisdb-order-request/includes',
);
$process = proc_open($command, array(
    0 => array('pipe', 'r'),
    1 => array('pipe', 'w'),
    2 => array('redirect', 1),
), $pipes, $root);
if (!is_resource($process)) {
    unlink($report_file);
    fwrite(STDERR, "Cannot start PHPCS.\n");
    exit(2);
}
fclose($pipes[0]);
$output = stream_get_contents($pipes[1]);
fclose($pipes[1]);
$status = proc_close($process);
$json = file_get_contents($report_file);
unlink($report_file);
$report = json_decode($json, true);
if ($status > 2 || !is_array($report) || !isset($report['totals'], $report['files'])) {
    fwrite(STDERR, "PHPCS did not produce a valid report (exit $status):\n$output\n");
    exit(2);
}

$root_prefix = str_replace('\\', '/', realpath($root)) . '/';
$counts = array();
foreach ($report['files'] as $file => $details) {
    $normalized = str_replace('\\', '/', $file);
    if (strncasecmp($normalized, $root_prefix, strlen($root_prefix)) !== 0) {
        fwrite(STDERR, "PHPCS reported a file outside the repository: $file\n");
        exit(2);
    }
    $relative = substr($normalized, strlen($root_prefix));
    foreach ($details['messages'] as $message) {
        $key = $relative . '|' . $message['type'] . '|' . $message['source'];
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }
}
ksort($counts);
$baseline_file = $root . '/tests/phpcs-baseline.json';
if (in_array('--write-baseline', $argv, true)) {
    if (file_put_contents($baseline_file, json_encode($counts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
        fwrite(STDERR, "Cannot write the PHPCS baseline.\n");
        exit(2);
    }
    echo "Recorded " . count($counts) . " existing diagnostic categories.\n";
    exit(0);
}
$baseline = is_file($baseline_file) ? json_decode(file_get_contents($baseline_file), true) : null;
if (!is_array($baseline)) {
    fwrite(STDERR, "Missing or invalid PHPCS baseline.\n");
    exit(2);
}
$increases = 0;
foreach ($counts as $key => $count) {
    $allowed = $baseline[$key] ?? 0;
    if ($count > $allowed) {
        fwrite(STDERR, "$key: $count diagnostics, baseline $allowed\n");
        $increases++;
    }
}
if ($increases) {
    fwrite(STDERR, "PHPCS detected $increases increased diagnostic categories.\n");
    exit(1);
}
echo "PHPCS: no diagnostic category exceeds the recorded baseline.\n";
