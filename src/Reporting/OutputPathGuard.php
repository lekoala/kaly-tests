<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use FilesystemIterator;
use InvalidArgumentException;
use Kaly\Tests\Definition\TestFile;
use Kaly\Tests\Definition\TestSource;
use Kaly\Tests\Filesystem\AtomicFileWriter;
use Kaly\Tests\Selection\GitChanges;
use Kaly\Tests\Selection\SelectionError;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

use function array_key_exists;
use function array_unique;
use function array_values;
use function basename;
use function count;
use function dirname;
use function is_dir;
use function is_file;
use function is_link;
use function is_string;
use function mkdir;
use function preg_match;
use function readlink;
use function realpath;
use function rtrim;
use function sprintf;
use function str_replace;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function usort;

use const PHP_OS_FAMILY;

/**
 * Shared canonical validation and final-write policy for machine-readable reports.
 *
 * The guard deliberately does not promise protection against a malicious
 * workspace. It prevents operator mistakes: overwriting known inputs, runner
 * state, or Git-tracked project files through lexical or symlink aliases.
 *
 * @internal
 */
final class OutputPathGuard
{
    private readonly string $root;

    /** @var array<string, string>|null */
    private ?array $trackedCanonicalPaths = null;

    public function __construct(string $root)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
    }

    /**
     * @param array<string, string> $protectedInputs Input label => path
     * @return string Absolute output path to use for writing
     */
    public function validate(string $path, string $option, array $protectedInputs = []): string
    {
        $absolute = $this->absolute($path);

        if (str_ends_with($absolute, '/')) {
            throw new InvalidArgumentException($option . ' cannot write to a directory path: ' . $absolute);
        }

        if (is_dir($absolute)) {
            throw new InvalidArgumentException($option . ' cannot write to a directory: ' . $absolute);
        }

        foreach ($protectedInputs as $label => $inputPath) {
            if ($inputPath === '') {
                continue;
            }

            if ($this->samePath($absolute, $this->absolute($inputPath))) {
                throw new InvalidArgumentException(sprintf(
                    '%s would overwrite %s. Choose another report path.',
                    $option,
                    $label,
                ));
            }
        }

        $canonicalOutput = $this->canonicalKey($this->canonicalExistingPath($absolute));
        $tracked = $this->trackedCanonicalPaths();

        if (array_key_exists($canonicalOutput, $tracked)) {
            throw new InvalidArgumentException(sprintf(
                '%s would overwrite the Git-tracked file %s. Choose another report path.',
                $option,
                $tracked[$canonicalOutput],
            ));
        }

        return $absolute;
    }

    /**
     * Validates a machine-readable output that must never replace a PHP source file.
     *
     * JSON, XML and NDJSON outputs are not executable PHP, so an existing PHP
     * path is unsafe even when custom selection or a symlink kept it out of the
     * lexical inventory. A test-convention path is unsafe even before it exists
     * because discovery would treat that name as a test input.
     *
     * @param array<string, string> $protectedInputs Input label => path
     */
    public function validateNonPhpOutput(string $path, string $option, array $protectedInputs = []): string
    {
        $absolute = $this->validate($path, $option, $protectedInputs);
        $canonicalOutputPath = $this->canonicalExistingPath($absolute);

        if (TestFile::isTest($absolute)) {
            throw new InvalidArgumentException(sprintf(
                '%s cannot use the test file path %s. Choose another report path.',
                $option,
                $absolute,
            ));
        }

        if (TestFile::isTest($canonicalOutputPath)) {
            throw new InvalidArgumentException(sprintf(
                '%s cannot use the test file path %s. Choose another report path.',
                $option,
                $canonicalOutputPath,
            ));
        }

        if (is_file($canonicalOutputPath) && str_ends_with(strtolower($canonicalOutputPath), '.php')) {
            throw new InvalidArgumentException(sprintf(
                '%s would overwrite the PHP file %s. Choose another report path.',
                $option,
                $canonicalOutputPath,
            ));
        }

        return $absolute;
    }

    /**
     * Writes a final report through an exclusively created temporary file.
     *
     * Progressive outputs such as NDJSON event streams must not use this
     * method: their partial contents are part of their contract.
     */
    public function writeAtomic(string $path, string $contents, string $label): void
    {
        $absolute = $this->absolute($path);

        if (str_ends_with($absolute, '/')) {
            throw new InvalidArgumentException('Cannot write ' . $label . ' to a directory path: ' . $absolute);
        }

        $writePath = $this->canonicalExistingPath($absolute);

        if (is_dir($writePath)) {
            throw new InvalidArgumentException('Cannot write ' . $label . ' to a directory: ' . $absolute);
        }

        $directory = dirname($writePath);

        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new InvalidArgumentException('Cannot create report directory: ' . $directory);
        }

        try {
            AtomicFileWriter::write($writePath, $contents, $label);
        } catch (RuntimeException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Finds existing test definition files without loading them.
     *
     * This is deliberately a filesystem inventory, not discovery: it has no
     * user-code side effects and invalid paths are left for discovery to report.
     *
     * @param list<string> $paths Files or directories
     * @return list<string> Absolute test file paths
     */
    public function testInputFiles(array $paths): array
    {
        $files = [];

        foreach ($paths as $path) {
            $absolute = $this->absolute($path);

            if (is_file($absolute)) {
                if (TestFile::isTest($absolute)) {
                    $files[] = $absolute;
                }

                continue;
            }

            if (!is_dir($absolute)) {
                continue;
            }

            try {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY,
                    RecursiveIteratorIterator::CATCH_GET_CHILD,
                );

                foreach ($iterator as $file) {
                    if (!$file instanceof SplFileInfo || !$file->isFile()) {
                        continue;
                    }

                    $pathname = $this->normalizePath($file->getPathname());

                    if (TestFile::isTest($pathname)) {
                        $files[] = $pathname;
                    }
                }
            } catch (Throwable) {
                // Output protection is best-effort for unreadable inventory
                // siblings; discovery remains responsible for the paths it reads.
                continue;
            }
        }

        $files = array_values(array_unique($files));
        usort($files, static fn (string $left, string $right): int => $left <=> $right);

        return $files;
    }

    public function samePath(string $left, string $right): bool
    {
        $left = $this->canonicalExistingPath($left);
        $right = $this->canonicalExistingPath($right);

        return PHP_OS_FAMILY === 'Windows'
            ? strtolower($left) === strtolower($right)
            : $left === $right;
    }

    public function absolute(string $path): string
    {
        $path = $this->normalizePath($path);
        $root = rtrim($this->normalizePath($this->root), '/');

        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            return $path;
        }

        return $root . '/' . $path;
    }

    /** @return array<string, string> Canonical absolute path => Git-relative path */
    private function trackedCanonicalPaths(): array
    {
        if ($this->trackedCanonicalPaths !== null) {
            return $this->trackedCanonicalPaths;
        }

        $this->trackedCanonicalPaths = [];
        $git = new GitChanges();

        if (!$git->isRepository($this->root)) {
            return $this->trackedCanonicalPaths;
        }

        try {
            $tracked = $git->trackedFiles($this->root);
        } catch (SelectionError $error) {
            throw new InvalidArgumentException('Cannot verify Git-tracked report path collisions. ' . $error->getMessage(), 0, $error);
        }

        foreach ($tracked as $relative) {
            $candidate = $this->canonicalKey($this->canonicalExistingPath($this->root . '/' . $relative));
            $this->trackedCanonicalPaths[$candidate] = $relative;
        }

        return $this->trackedCanonicalPaths;
    }

    /**
     * Collapse lexical aliases, then resolve the existing file or its nearest
     * existing parent so symlinked report directories compare correctly even
     * when the output file itself does not exist yet.
     */
    private function canonicalExistingPath(string $path, int $depth = 0): string
    {
        $path = $this->normalizePath($path);

        if ($depth >= 10) {
            return $this->canonicalPath($path);
        }

        if (is_link($path)) {
            $target = readlink($path);

            if (is_string($target)) {
                $target = $this->normalizePath($target);

                if (!str_starts_with($target, '/') && preg_match('/^[A-Za-z]:\//', $target) !== 1) {
                    $target = dirname($path) . '/' . $target;
                }

                return $this->canonicalExistingPath($target, $depth + 1);
            }
        }

        $missing = [];
        $current = $path;
        $steps = 0;

        while ($steps < 64) {
            $steps++;
            $real = realpath($current);

            if ($real !== false) {
                $resolved = $this->normalizePath($real);

                for ($index = count($missing) - 1; $index >= 0; $index--) {
                    $resolved .= '/' . $missing[$index];
                }

                return $this->canonicalPath($resolved);
            }

            $base = basename($current);
            $parent = dirname($current);

            if ($base === '' || $parent === $current) {
                break;
            }

            $missing[] = $base;
            $current = $parent;
        }

        return $this->canonicalPath($path);
    }

    private function canonicalPath(string $path): string
    {
        return TestSource::canonicalPath($path);
    }

    private function canonicalKey(string $path): string
    {
        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
