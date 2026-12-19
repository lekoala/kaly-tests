<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

use function array_unique;
use function array_values;
use function get_debug_type;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function ob_end_clean;
use function ob_get_clean;
use function ob_get_level;
use function ob_start;
use function preg_match;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use function usort;
use function var_export;

/**
 * Loads test files and freezes their definitions.
 *
 * Functional test files are executable definition producers: they are
 * required on every discovery from a static closure, so Discovery's locals are
 * not exposed. PHP require is not a sandbox. Such a file must return a
 * TestDefinition or a list of TestDefinition. Class-based files declare one or
 * more concrete TestCase classes; they are loaded with require_once because
 * their PHP symbols are process-global, while their instances are created only
 * when a case executes.
 *
 * The id is derived from the relative file path and the declaration names:
 * renaming either changes the id. Test files must be deterministic and must
 * not produce output. Catchable ParseError/Error become DiscoveryError; fatal
 * compile errors, exit() and OOM are not catchable.
 *
 * @internal
 */
final class Discovery
{
    /**
     * @param list<string> $paths Files or directories
     * @param bool $allowEmpty Return an empty list instead of failing when no
     *        test file is found. The CLI reports that case as no_tests_found.
     * @return list<DiscoveredTest>
     */
    public function discover(array $paths, string $root, bool $allowEmpty = false): array
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $files = [];

        foreach ($paths as $path) {
            $absolute = $this->absolute($path, $root);

            if (is_file($absolute)) {
                if (!TestFile::isTest($absolute)) {
                    throw new DiscoveryError('Not a test file: ' . $absolute);
                }

                $files[] = str_replace('\\', '/', $absolute);

                continue;
            }

            if (!is_dir($absolute)) {
                throw new DiscoveryError('Test path not found: ' . $absolute);
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );

            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo) {
                    continue;
                }

                if (!$file->isFile() || !TestFile::isTest($file->getFilename())) {
                    continue;
                }

                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }

        $files = array_values(array_unique($files));
        usort($files, static fn (string $a, string $b): int => $a <=> $b);

        if ($files === []) {
            if ($allowEmpty) {
                return [];
            }

            throw new DiscoveryError(sprintf(
                'No test files were found in: %s. Expected %s.',
                implode(', ', $paths),
                TestFile::conventionDescription(),
            ));
        }

        $tests = [];
        $ids = [];

        foreach ($files as $file) {
            $relative = $this->relative($file, $root);
            $definitions = $this->load($file, $relative);

            foreach ($definitions as $definition) {
                // Class-based tests carry a canonical symbolic identity
                // (fully qualified Class::method); the file is their location,
                // never a component of the identity. Functional definitions
                // keep the file-prefixed form because closures are anonymous.
                $canonical = $definition->canonicalIdentity();
                $id = $canonical ?? $relative . '::' . $definition->name();

                if (isset($ids[$id])) {
                    throw new DiscoveryError(sprintf(
                        'Duplicate test id "%s" in "%s" and "%s".',
                        $id,
                        $ids[$id],
                        $relative,
                    ));
                }

                $ids[$id] = $relative;
                $tests[] = new DiscoveredTest($id, $relative, $definition);
            }
        }

        if ($tests === []) {
            throw new DiscoveryError('No test definitions were discovered.');
        }

        return $tests;
    }

    /** @return list<TestDefinition> */
    private function load(string $file, string $relative): array
    {
        $classBased = TestFile::isClassBased($file);
        $classNames = $classBased ? ClassDiscovery::classNamesIn($file) : [];
        $bufferLevel = ob_get_level();
        $diagnostics = [];
        ob_start();
        set_error_handler(static function (int $severity, string $message, string $errorFile, int $line) use (&$diagnostics): bool {
            if ((error_reporting() & $severity) === 0) {
                return true;
            }

            $diagnostics[] = [
                'severity' => $severity,
                'message' => $message,
                'file' => $errorFile,
                'line' => $line,
            ];

            return true;
        });

        try {
            // A static closure keeps Discovery's locals ($this, $relative,
            // $bufferLevel) out of the required file's scope. PHP require is
            // still not a security sandbox. Functional files are executable
            // definition producers and must run every time. Class files declare
            // process-global PHP symbols, so require_once also makes discovery
            // safe when the same class file was already autoloaded.
            if ($classBased) {
                $result = (static function (string $path): mixed {
                    return require_once $path;
                })($file);
            } else {
                $result = (static function (string $path): mixed {
                    return require $path;
                })($file);
            }
        } catch (Throwable $exception) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            throw new DiscoveryError(sprintf(
                'Could not load "%s": %s: %s',
                $relative,
                $exception::class,
                $exception->getMessage(),
            ), 0, $exception);
        } finally {
            restore_error_handler();
        }

        $output = (string) ob_get_clean();

        if ($diagnostics !== []) {
            $details = [];

            foreach ($diagnostics as $diagnostic) {
                $details[] = $this->diagnosticName($diagnostic['severity']) . ":\n"
                    . $diagnostic['message'] . "\n"
                    . 'at ' . $diagnostic['file'] . ':' . $diagnostic['line'];
            }

            throw new DiscoveryError(sprintf(
                "Discovery failed in %s\n\n%s",
                $relative,
                implode("\n\n", $details),
            ));
        }

        if (trim($output) !== '') {
            throw new DiscoveryError(sprintf(
                'Test file produced unexpected output during discovery in %s: %s',
                $relative,
                var_export($output, true),
            ));
        }

        if ($classBased) {
            return ClassDiscovery::definitionsFromClasses($classNames, $relative);
        }

        if ($result instanceof TestDefinition) {
            return [$result];
        }

        if (!is_array($result)) {
            throw new DiscoveryError(sprintf(
                'Test file "%s" must return a TestDefinition or an array of TestDefinition, got %s.',
                $relative,
                get_debug_type($result),
            ));
        }

        $definitions = array_values($result);

        if ($definitions === []) {
            throw new DiscoveryError(sprintf('Test file "%s" returned no definitions.', $relative));
        }

        foreach ($definitions as $index => $definition) {
            if (!$definition instanceof TestDefinition) {
                throw new DiscoveryError(sprintf(
                    'Test file "%s" returned an invalid value at index %d: expected TestDefinition, got %s.',
                    $relative,
                    $index,
                    get_debug_type($definition),
                ));
            }
        }

        /** @var list<TestDefinition> $definitions */
        return $definitions;
    }

    private function diagnosticName(int $severity): string
    {
        return match ($severity) {
            E_WARNING => 'PHP Warning',
            E_USER_WARNING => 'PHP User Warning',
            E_NOTICE => 'PHP Notice',
            E_USER_NOTICE => 'PHP User Notice',
            E_DEPRECATED => 'PHP Deprecated',
            E_USER_DEPRECATED => 'PHP User Deprecated',
            default => 'PHP Diagnostic',
        };
    }

    private function absolute(string $directory, string $root): string
    {
        $directory = str_replace('\\', '/', $directory);

        if (str_starts_with($directory, '/') || preg_match('/^[A-Za-z]:\//', $directory) === 1) {
            return rtrim($directory, '/');
        }

        return rtrim($root . '/' . $directory, '/');
    }

    private function relative(string $file, string $root): string
    {
        $file = str_replace('\\', '/', $file);

        if (str_starts_with($file, $root . '/')) {
            return substr($file, strlen($root) + 1);
        }

        return $file;
    }
}
