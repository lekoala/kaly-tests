<?php

declare(strict_types=1);

/**
 * Runs the independent contract harnesses.
 *
 * Each harness is a separate process because they define their own global
 * helpers and terminate with exit(). The current zend.assertions value is
 * forwarded explicitly: php -d options are not inherited by child processes.
 */

$scripts = [
    __DIR__ . '/contracts/engine.php',
    __DIR__ . '/contracts/selection.php',
    __DIR__ . '/contracts/parallel.php',
];

$assertions = (string) ini_get('zend.assertions');
$environment = getenv();
$environment['KALY_TEST_EXPECT_ASSERTIONS'] = $assertions;
$status = 0;

foreach ($scripts as $script) {
    $command = [PHP_BINARY, '-d', 'zend.assertions=' . $assertions, $script];
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-run-err-');

    if ($stderrFile === false) {
        fwrite(STDERR, 'Cannot create temporary stderr file for: ' . $script . "\n");
        $status = 1;

        continue;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['file', $stderrFile, 'w'],
    ];

    $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);

    if (!is_resource($process)) {
        unlink($stderrFile);
        fwrite(STDERR, 'Cannot start contract harness: ' . $script . "\n");
        $status = 1;

        continue;
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';

    if (is_file($stderrFile)) {
        unlink($stderrFile);
    }

    fwrite(STDOUT, $stdout);
    fwrite(STDERR, $stderr);

    if ($exit !== 0 && $status === 0) {
        $status = $exit;
    }
}

exit($status);
