<?php

declare(strict_types=1);

use function Kaly\Tests\TestSupport\create_temp_directory;
use function Kaly\Tests\TestSupport\remove_tree;
use function Kaly\Tests\TestSupport\run_process;
use function Kaly\Tests\TestSupport\write_file;

require_once __DIR__ . '/../Support/Primitives.php';

/**
 * Small procedural support layer for independent contract harnesses.
 *
 * Assertion helpers deliberately use PHP errors and process exits instead of
 * the Kaly assertion or execution machinery. Filesystem and process primitives
 * are runner-neutral and shared with native test resources.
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

function completeContractHarness(string $name, string $skipReason = ''): void
{
    $checks = ContractHarnessState::$checks;
    printf(
        "%s contract harness %s (%d checks).\n",
        ucfirst($name),
        $skipReason === '' ? 'passed' : 'skipped',
        $checks,
    );
    echo 'KALY_CONTRACT_COMPLETE name=' . $name . ' checks=' . $checks
        . ($skipReason === '' ? '' : ' skipped=' . $skipReason)
        . "\n";
}

function makeTempDir(string $prefix): string
{
    try {
        $dir = create_temp_directory($prefix);
    } catch (RuntimeException $exception) {
        fwrite(STDERR, 'FAIL: ' . $exception->getMessage() . "\n");
        exit(1);
    }

    ContractHarnessState::$directories[] = $dir;

    return $dir;
}

function removeTree(string $dir): bool
{
    return remove_tree($dir);
}

register_shutdown_function(static function (): void {
    foreach (ContractHarnessState::$directories as $directory) {
        removeTree($directory);
    }
});

function putFile(string $root, string $relative, string $contents): string
{
    try {
        return write_file($root, $relative, $contents);
    } catch (RuntimeException $exception) {
        fwrite(STDERR, 'FAIL: ' . $exception->getMessage() . "\n");
        exit(1);
    }
}

/**
 * @param array<int, string>|string $command
 * @param array<string, string> $environment
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runProcess(array|string $command, string $cwd, array $environment = []): array
{
    $processEnvironment = null;

    if ($environment !== []) {
        $processEnvironment = getenv();

        foreach ($environment as $name => $value) {
            $processEnvironment[$name] = $value;
        }
    }

    try {
        return run_process($command, $cwd, $processEnvironment);
    } catch (RuntimeException $exception) {
        fwrite(STDERR, 'FAIL: ' . $exception->getMessage() . "\n");
        exit(1);
    }
}

/** @return array<string, mixed> */
function readJson(string $path): array
{
    $document = json_decode((string) file_get_contents($path), true);
    check(is_array($document), 'JSON document can be decoded: ' . $path);

    return $document;
}
