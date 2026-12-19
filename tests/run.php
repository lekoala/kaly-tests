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
    __DIR__ . '/contracts/infrastructure.php',
    __DIR__ . '/contracts/consumer.php',
    __DIR__ . '/contracts/documentation.php',
    __DIR__ . '/contracts/engine.php',
    __DIR__ . '/contracts/addressability.php',
    __DIR__ . '/contracts/events.php',
    __DIR__ . '/contracts/selection.php',
    __DIR__ . '/contracts/parallel.php',
    __DIR__ . '/contracts/catalog.php',
    __DIR__ . '/contracts/http.php',
    __DIR__ . '/contracts/web.php',
    __DIR__ . '/contracts/mutation.php',
];

function removeTempFile(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    set_error_handler(static fn (): bool => true);

    try {
        unlink($path);
    } finally {
        restore_error_handler();
    }
}

$assertions = (string) ini_get('zend.assertions');
$environment = getenv();
unset($environment['FORCE_COLOR'], $environment['NO_COLOR']);
$environment['KALY_TEST_EXPECT_ASSERTIONS'] = $assertions;
$status = 0;

foreach ($scripts as $script) {
    $command = [PHP_BINARY, '-d', 'zend.assertions=' . $assertions, $script];
    $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-harness-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-harness-err-');

    if ($stdoutFile === false || $stderrFile === false) {
        fwrite(STDERR, "Cannot create harness capture files.\n");
        $status = 1;

        continue;
    }

    // Capture to files instead of pipes: a harness that writes more than the
    // Windows pipe buffer to stderr would otherwise deadlock a supervisor that
    // drains stdout first.
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $stdoutFile, 'w'],
        2 => ['file', $stderrFile, 'w'],
    ];

    $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);

    if (!is_resource($process)) {
        removeTempFile($stdoutFile);
        removeTempFile($stderrFile);
        fwrite(STDERR, 'Cannot start contract harness: ' . $script . "\n");
        $status = 1;

        continue;
    }

    fclose($pipes[0]);
    $exit = proc_close($process);
    $stdout = (string) file_get_contents($stdoutFile);
    $stderr = (string) file_get_contents($stderrFile);
    removeTempFile($stdoutFile);
    removeTempFile($stderrFile);

    $harness = basename($script, '.php');
    $completionFailure = null;
    $markerCount = preg_match_all(
        '/^KALY_CONTRACT_COMPLETE name=([a-z-]+) checks=(\\d+)(?: skipped=([a-z0-9-]+))?$/m',
        $stdout,
        $markers,
        PREG_SET_ORDER,
    );

    if ($markerCount !== 1) {
        $completionFailure = 'missing or duplicate completion marker';
    } else {
        $marker = $markers[0];
        $checks = (int) $marker[2];
        $skip = $marker[3] ?? '';
        $authorizedSkip = ['infrastructure' => 'symbolic-links-unavailable'][$harness] ?? null;

        if ($marker[1] !== $harness) {
            $completionFailure = 'completion marker names ' . $marker[1] . ' instead of ' . $harness;
        } elseif ($checks === 0 && $skip === '') {
            $completionFailure = 'zero checks without an explicit authorized skip';
        } elseif ($skip !== '' && $skip !== $authorizedSkip) {
            $completionFailure = 'unauthorized skip reason ' . $skip;
        }
    }

    fwrite(STDOUT, $stdout);
    fwrite(STDERR, $stderr);

    if ($completionFailure !== null) {
        fwrite(STDERR, 'FAIL: ' . $harness . ' harness completion protocol: ' . $completionFailure . ".\n");

        if ($status === 0) {
            $status = 1;
        }
    }

    if ($exit !== 0 && $status === 0) {
        $status = $exit;
    }
}

exit($status);
