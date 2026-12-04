<?php

declare(strict_types=1);

namespace Kaly\Tests\SelfTest;

use RuntimeException;
use Throwable;
use Kaly\Tests\Selection\SelectionConfig;

use function Kaly\Tests\TestSupport\create_temp_directory;
use function Kaly\Tests\TestSupport\remove_tree;
use function Kaly\Tests\TestSupport\run_process;
use function Kaly\Tests\TestSupport\write_file;
use function array_merge;
use function file_exists;
use function implode;
use function is_dir;
use function getenv;
use function is_array;
use function mkdir;

/**
 * Real disposable Git repository used by the native selection self-tests.
 *
 * @internal test support, not part of the public API
 */
final class TemporaryGitRepository
{
    private readonly string $root;

    private readonly string $gitBinary;

    public function __construct(?string $root = null, string $gitBinary = 'git')
    {
        if ($root === null) {
            $root = create_temp_directory('kaly-unit-repository');
        } else {
            if (is_dir($root) || file_exists($root)) {
                throw new RuntimeException('Temporary Git repository path already exists: ' . $root);
            }

            if (!mkdir($root, 0o777, true) && !is_dir($root)) {
                throw new RuntimeException('Cannot create temporary Git repository: ' . $root);
            }
        }

        $this->root = $root;
        $this->gitBinary = $gitBinary;

        try {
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
            $this->put('tests/support.php', "<?php\n");
            $this->put('README.md', "# Fixture\n");

            $this->git(['add', '-A']);
            $this->git(['commit', '-m', 'initial fixture']);
        } catch (Throwable $exception) {
            $cleanupDiagnostic = null;

            try {
                if (!remove_tree($this->root)) {
                    $cleanupDiagnostic = 'partial cleanup failed';
                }
            } catch (Throwable $cleanupException) {
                $cleanupDiagnostic = 'partial cleanup failed: ' . $cleanupException->getMessage();
            }

            $message = 'Cannot initialize temporary Git repository at ' . $this->root . ': ' . $exception->getMessage();

            if ($cleanupDiagnostic !== null) {
                $message .= ' (' . $cleanupDiagnostic . ')';
            }

            throw new RuntimeException($message, 0, $exception);
        }
    }

    public function root(): string
    {
        return $this->root;
    }

    public function put(string $relative, string $contents): void
    {
        write_file($this->root, $relative, $contents);
    }

    public function config(): SelectionConfig
    {
        return SelectionConfig::create()
            ->tests('tests')
            ->module('Booking', 'Shared')
            ->module('Billing', 'Shared');
    }

    /** @return array<string, string>|null */
    private static function gitEnvironment(): ?array
    {
        $environment = getenv();

        if (!is_array($environment)) {
            return null;
        }

        foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_COMMON_DIR', 'GIT_NAMESPACE', 'GIT_PREFIX'] as $name) {
            unset($environment[$name]);
        }

        return $environment;
    }

    /** @param list<string> $arguments */
    public function git(array $arguments): string
    {
        $command = array_merge([$this->gitBinary, '-C', $this->root], $arguments);

        try {
            $result = run_process($command, $this->root, self::gitEnvironment());
        } catch (RuntimeException $exception) {
            throw new RuntimeException('Cannot start git ' . implode(' ', $arguments) . ': ' . $exception->getMessage(), 0, $exception);
        }

        if ($result['exit'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . $result['stderr']);
        }

        return $result['stdout'];
    }

    public function remove(): void
    {
        if (!remove_tree($this->root)) {
            throw new RuntimeException('Cannot remove temporary Git repository: ' . $this->root);
        }
    }
}
