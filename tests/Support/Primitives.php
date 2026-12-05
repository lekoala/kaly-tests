<?php

declare(strict_types=1);

namespace Kaly\Tests\TestSupport;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function bin2hex;
use function chmod;
use function clearstatcache;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_resource;
use function ltrim;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function restore_error_handler;
use function rmdir;
use function rtrim;
use function set_error_handler;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;

/** @internal Runner-neutral test infrastructure primitive. */
function create_temp_directory(string $prefix): string
{
    $directory = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . '-' . bin2hex(random_bytes(6));

    if (!mkdir($directory, 0o777, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create temporary directory: ' . $directory);
    }

    return $directory;
}

/**
 * Removes a tree without following or chmodding symbolic links.
 *
 * Returns false instead of throwing so callers can preserve a primary failure
 * and still report incomplete cleanup explicitly.
 *
 * @internal Runner-neutral test infrastructure primitive.
 */
function remove_tree(string $directory): bool
{
    if (!is_dir($directory)) {
        return true;
    }

    // Git writes read-only object files, which unlink() cannot remove on
    // Windows. Retry briefly after clearing attributes so a transient handle
    // cannot turn cleanup into a false failure.
    for ($attempt = 0; $attempt < 5; $attempt++) {
        set_error_handler(static fn (): bool => true);

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $item) {
                if (!$item instanceof SplFileInfo) {
                    continue;
                }

                $path = $item->getPathname();

                if ($item->isLink()) {
                    // Windows represents directory symlinks as directories and
                    // removes the link itself through rmdir(); POSIX unlinks it.
                    if (PHP_OS_FAMILY === 'Windows' && $item->isDir()) {
                        rmdir($path);
                    } else {
                        unlink($path);
                    }

                    continue;
                }

                chmod($path, $item->isDir() ? 0o777 : 0o666);

                if ($item->isDir()) {
                    rmdir($path);
                    continue;
                }

                unlink($path);
            }

            chmod($directory, 0o777);
            rmdir($directory);
        } finally {
            restore_error_handler();
        }

        clearstatcache(true, $directory);

        if (!is_dir($directory)) {
            return true;
        }

        usleep(50_000);
    }

    return false;
}

/** @internal Runner-neutral test infrastructure primitive. */
function write_file(string $root, string $relative, string $contents): string
{
    $path = $root . '/' . ltrim($relative, '/');
    $directory = dirname($path);

    if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create fixture directory: ' . $directory);
    }

    if (file_put_contents($path, $contents) === false) {
        throw new RuntimeException('Cannot write fixture file: ' . $path);
    }

    return $path;
}

/**
 * Runs a process without pipe-buffer deadlocks: both output streams are
 * captured in files before they are read.
 *
 * @param array<int, string>|string $command
 * @param array<string, string>|null $environment
 * @return array{exit: int, stdout: string, stderr: string}
 * @internal Runner-neutral test infrastructure primitive.
 */
function run_process(array|string $command, string $cwd, ?array $environment = null): array
{
    $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-test-process-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-test-process-err-');

    if ($stdoutFile === false || $stderrFile === false) {
        throw new RuntimeException('Cannot create process capture files.');
    }

    $pipes = [];
    $warning = null;
    set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
        $warning = $message;

        return true;
    });

    try {
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
            $pipes,
            $cwd,
            $environment,
        );
    } finally {
        restore_error_handler();
    }

    if (!is_resource($process)) {
        unlink($stdoutFile);
        unlink($stderrFile);

        throw new RuntimeException('Cannot launch process' . ($warning === null ? '.' : ': ' . $warning));
    }

    fclose($pipes[0]);
    $exit = proc_close($process);
    $stdout = (string) file_get_contents($stdoutFile);
    $stderr = (string) file_get_contents($stderrFile);
    unlink($stdoutFile);
    unlink($stderrFile);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}
