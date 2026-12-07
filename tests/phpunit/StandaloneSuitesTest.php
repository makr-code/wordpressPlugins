<?php

use PHPUnit\Framework\TestCase;

final class StandaloneSuitesTest extends TestCase
{
    public static function standaloneSuites(): array
    {
        $root = dirname(__DIR__, 2);
        $files = glob($root . '/themisdb-order-request/tests/*.test.php');
        $files = array_filter($files, static function ($file) {
            return substr($file, -12) !== '-wp.test.php';
        });
        $files[] = $root . '/themisdb-support-portal/tests/recovery.test.php';
        $files[] = $root . '/themisdb-github-bridge/tests/client.test.php';
        $files[] = $root . '/themisdb-github-bridge/tests/ticket-sync.test.php';
        $suites = array();
        foreach ($files as $file) {
            $suites[basename($file)] = array($file);
        }
        return $suites;
    }

    /**
     * @dataProvider standaloneSuites
     */
    public function testStandaloneSuite(string $file): void
    {
        $process = proc_open(array(PHP_BINARY, $file), array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('redirect', 1),
        ), $pipes, dirname(__DIR__, 2));
        self::assertIsResource($process, 'Could not start ' . $file);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $file . PHP_EOL . $output);
    }
}
