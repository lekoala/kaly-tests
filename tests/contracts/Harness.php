<?php

declare(strict_types=1);

/**
 * Small procedural support layer for independent contract harnesses.
 *
 * These helpers deliberately use PHP errors and process exits instead of the
 * Kaly assertion or execution machinery. They are shared infrastructure for
 * harness code, not a second test framework.
 */

final class ContractHarnessState
{
    public static int $checks = 0;

    /** @var list<string> */
    public static array $directories = [];
}

function check(bool $condition, string $message): void
{
    ContractHarnessState::$checks++;

    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
}

function checkSame(mixed $expected, mixed $actual, string $message): void
{
    ContractHarnessState::$checks++;

    if ($expected !== $actual) {
        fwrite(
            STDERR,
            'FAIL: ' . $message . "\n"
            . '  expected: ' . var_export($expected, true) . "\n"
            . '  actual:   ' . var_export($actual, true) . "\n",
        );
        exit(1);
    }
}

function checkContains(string $needle, string $haystack, string $message): void
{
    check(str_contains($haystack, $needle), $message . ' (missing: ' . $needle . ')');
}

function makeTempDir(string $prefix): string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . '-' . bin2hex(random_bytes(6));

    if (!mkdir($dir, 0o777, true) && !is_dir($dir)) {
        fwrite(STDERR, 'FAIL: Cannot create temp dir: ' . $dir . "\n");
        exit(1);
    }

    ContractHarnessState::$directories[] = $dir;

    return $dir;
}

function removeTree(string $dir): bool
{
    if (!is_dir($dir)) {
        return true;
    }

    // Git writes read-only object files, which unlink() cannot remove on
    // Windows. Retry briefly after clearing attributes so a transient handle
    // cannot turn harness cleanup into a false failure.
    for ($attempt = 0; $attempt < 5; $attempt++) {
        set_error_handler(static fn (): bool => true);

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $item) {
                if (!$item instanceof SplFileInfo) {
                    continue;
                }

                $path = $item->getPathname();
                chmod($path, $item->isDir() && !$item->isLink() ? 0o777 : 0o666);

                if ($item->isDir() && !$item->isLink()) {
                    rmdir($path);
                    continue;
                }

                unlink($path);
            }

            chmod($dir, 0o777);
            rmdir($dir);
        } finally {
            restore_error_handler();
        }

        clearstatcache(true, $dir);

        if (!is_dir($dir)) {
            return true;
        }

        usleep(50_000);
    }

    return false;
}

register_shutdown_function(static function (): void {
    foreach (ContractHarnessState::$directories as $directory) {
        removeTree($directory);
    }
});

function putFile(string $root, string $relative, string $contents): string
{
    $path = $root . '/' . ltrim($relative, '/');
    $directory = dirname($path);

    if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
        fwrite(STDERR, 'FAIL: Cannot create fixture directory: ' . $directory . "\n");
        exit(1);
    }

    file_put_contents($path, $contents);

    return $path;
}

/**
 * Runs a process without pipe-buffer deadlocks: both output streams are
 * captured in files before they are read.
 *
 * @param array<int, string>|string $command
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runProcess(array|string $command, string $cwd): array
{
    $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-contract-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-contract-err-');

    if ($stdoutFile === false || $stderrFile === false) {
        fwrite(STDERR, 'FAIL: Cannot create process capture files.' . "\n");
        exit(1);
    }

    $pipes = [];
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
        $pipes,
        $cwd,
    );

    if (!is_resource($process)) {
        unlink($stdoutFile);
        unlink($stderrFile);
        fwrite(STDERR, 'FAIL: Cannot launch process.' . "\n");
        exit(1);
    }

    fclose($pipes[0]);
    $exit = proc_close($process);
    $stdout = (string) file_get_contents($stdoutFile);
    $stderr = (string) file_get_contents($stderrFile);
    unlink($stdoutFile);
    unlink($stderrFile);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** @return array<string, mixed> */
function readJson(string $path): array
{
    $document = json_decode((string) file_get_contents($path), true);
    check(is_array($document), 'JSON document can be decoded: ' . $path);

    return $document;
}
