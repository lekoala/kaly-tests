<?php

declare(strict_types=1);

/**
 * Independent probe for shared test-infrastructure primitives.
 *
 * This validates harness safety itself; it does not use or validate the runner.
 */

require __DIR__ . '/Harness.php';

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if ($expectedAssertions !== false && (string) ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: zend.assertions mismatch in infrastructure harness.' . "\n");
    exit(1);
}

echo 'Infrastructure contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

$target = makeTempDir('kaly-external-target');
putFile($target, 'keep.txt', 'keep');
putFile($target, 'nested/keep.txt', 'nested');
chmod($target . '/keep.txt', 0o444);
chmod($target . '/nested/keep.txt', 0o444);
chmod($target, 0o555);
$targetMode = fileperms($target) & 0o777;
$fileMode = fileperms($target . '/keep.txt') & 0o777;

$fixture = makeTempDir('kaly-symlink-fixture');
set_error_handler(static fn (): bool => true);

try {
    $linked = symlink($target, $fixture . '/linked-target');
} finally {
    restore_error_handler();
}

if (!$linked) {
    echo "Symlink cleanup probe skipped: symbolic links are unavailable.\n";
} else {
    check(removeTree($fixture), 'Fixture tree containing a symbolic link is removed.');
    check(!is_dir($fixture), 'Fixture directory is removed.');
    check(is_file($target . '/keep.txt'), 'Symlink cleanup does not unlink the external target file.');
    check(is_file($target . '/nested/keep.txt'), 'Symlink cleanup does not traverse into the external target.');

    if (PHP_OS_FAMILY !== 'Windows') {
        checkSame($targetMode, fileperms($target) & 0o777, 'Symlink cleanup preserves external directory permissions.');
        checkSame($fileMode, fileperms($target . '/keep.txt') & 0o777, 'Symlink cleanup preserves external file permissions.');
    }
}

printf("Infrastructure contract harness passed (%d checks).\n", ContractHarnessState::$checks);
exit(0);
