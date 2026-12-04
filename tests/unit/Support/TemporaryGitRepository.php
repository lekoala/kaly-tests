<?php

declare(strict_types=1);

namespace Kaly\Tests\SelfTest;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Kaly\Tests\Selection\SelectionConfig;

use function array_merge;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function implode;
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

/**
 * Real disposable Git repository used by the native selection self-tests.
 *
 * @internal test support, not part of the public API
 */
final class TemporaryGitRepository
{
    private readonly string $root;

    public function __construct()
    {
        $this->root = rtrim(sys_get_temp_dir(), '/\\') . '/kaly-unit-repository-' . bin2hex(random_bytes(6));

        if (!mkdir($this->root, 0o777, true) && !is_dir($this->root)) {
            throw new RuntimeException('Cannot create temporary Git repository: ' . $this->root);
        }

        $this->git(['init', '-b', 'main']);
        $this->git(['config', 'user.email', 'selftest@example.test']);
        $this->git(['config', 'user.name', 'Kaly Self Test']);
        $this->git(['config', 'commit.gpgsign', 'false']);

        $this->put('src/Booking/Service.php', "<?php\n");
        $this->put('src/Billing/Invoice.php', "<?php\n");
        $this->put('src/Shared/Util.php', "<?php\n");
        $this->put('tests/Booking/Service.test.php', "<?php\n");
        $this->put('tests/Billing/Invoice.test.php', "<?php\n");
        $this->put('tests/Shared/Util.test.php', "<?php\n");
        $this->put('README.md', "# Fixture\n");

        $this->git(['add', '-A']);
        $this->git(['commit', '-m', 'initial fixture']);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function put(string $relative, string $contents): void
    {
        $path = $this->root . '/' . ltrim($relative, '/');
        $directory = dirname($path);

        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create fixture directory: ' . $directory);
        }

        file_put_contents($path, $contents);
    }

    public function config(): SelectionConfig
    {
        return SelectionConfig::create()
            ->tests('tests')
            ->module('Booking', 'Shared')
            ->module('Billing', 'Shared');
    }

    /** @param list<string> $arguments */
    public function git(array $arguments): string
    {
        $command = array_merge(['git', '-C', $this->root], $arguments);
        $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-unit-git-out-');
        $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-unit-git-err-');

        if ($stdoutFile === false || $stderrFile === false) {
            throw new RuntimeException('Cannot create Git capture files.');
        }

        $pipes = [];
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
            $pipes,
            $this->root,
        );

        if (!is_resource($process)) {
            unlink($stdoutFile);
            unlink($stderrFile);

            throw new RuntimeException('Cannot start Git.');
        }

        fclose($pipes[0]);
        $exit = proc_close($process);
        $stdout = (string) file_get_contents($stdoutFile);
        $stderr = (string) file_get_contents($stderrFile);
        unlink($stdoutFile);
        unlink($stderrFile);

        if ($exit !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . $stderr);
        }

        return $stdout;
    }

    public function remove(): void
    {
        self::removeTree($this->root);
    }

    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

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
                    chmod($path, $item->isDir() && !$item->isLink() ? 0o777 : 0o666);

                    if ($item->isDir() && !$item->isLink()) {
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
                return;
            }

            usleep(50_000);
        }

        throw new RuntimeException('Cannot remove temporary Git repository: ' . $directory);
    }
}
