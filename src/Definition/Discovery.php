<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use FilesystemIterator;
use Kaly\Tests\Dataset;
use Kaly\Tests\Skip;
use Kaly\Tests\Test;
use Kaly\Tests\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;
use Throwable;

use function array_unique;
use function array_values;
use function class_exists;
use function count;
use function file_get_contents;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_string;
use function ltrim;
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
use function token_get_all;
use function trim;
use function usort;
use function var_export;

use const T_CLASS;
use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_DOUBLE_COLON;
use const T_NAME_QUALIFIED;
use const T_NEW;
use const T_NS_SEPARATOR;
use const T_STRING;
use const T_WHITESPACE;

/**
 * Loads test files and freezes their definitions.
 *
 * Functional test files are required once from a static closure, so
 * Discovery's locals are not exposed. PHP require is not a sandbox. Such a
 * file must return a TestDefinition or a list of TestDefinition. Class-based
 * files declare one or more concrete TestCase classes; their instances are
 * created only when a case executes.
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
                $id = $relative . '::' . $definition->name();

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
        $classNames = TestFile::isClassBased($file) ? $this->classNamesIn($file) : [];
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
            // still not a security sandbox.
            $result = (static function (string $path): mixed {
                return require $path;
            })($file);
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

        if (TestFile::isClassBased($file)) {
            return $this->definitionsFromClasses($classNames, $relative);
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

    /**
     * @param list<string> $classNames
     * @return list<TestDefinition>
     */
    private function definitionsFromClasses(array $classNames, string $relative): array
    {
        $definitions = [];
        $hasConcreteTestCase = false;
        $hasAbstractTestCase = false;

        foreach ($classNames as $className) {
            if (!class_exists($className, false)) {
                throw new DiscoveryError(sprintf(
                    'Class-based test file "%s" declares "%s", but the class was not defined.',
                    $relative,
                    $className,
                ));
            }

            $class = new ReflectionClass($className);

            if (!$class->isSubclassOf(TestCase::class)) {
                continue;
            }

            if ($class->isAbstract()) {
                $hasAbstractTestCase = true;
                continue;
            }

            $hasConcreteTestCase = true;
            $classDefinitions = [];
            $candidates = [];

            foreach ($class->getMethods() as $method) {
                $testAttributes = $method->getAttributes(Test::class);
                $isCandidate = str_starts_with($method->getName(), 'test') || $testAttributes !== [];

                if (!$isCandidate) {
                    continue;
                }

                if (count($testAttributes) > 1) {
                    throw new DiscoveryError(sprintf(
                        'Method "%s::%s" in "%s" uses #[Test] more than once.',
                        $class->getName(),
                        $method->getName(),
                        $relative,
                    ));
                }

                if (!$method->isPublic()) {
                    throw new DiscoveryError(sprintf(
                        'Test method "%s::%s" in "%s" must be public.',
                        $class->getName(),
                        $method->getName(),
                        $relative,
                    ));
                }

                if ($method->isStatic()) {
                    throw new DiscoveryError(sprintf(
                        'Test method "%s::%s" in "%s" must be an instance method.',
                        $class->getName(),
                        $method->getName(),
                        $relative,
                    ));
                }

                $candidates[] = ['method' => $method, 'test' => $testAttributes[0] ?? null];
            }

            usort($candidates, static function (array $left, array $right): int {
                $leftLine = $left['method']->getStartLine();
                $rightLine = $right['method']->getStartLine();
                $lineOrder = (is_int($leftLine) ? $leftLine : 0) <=> (is_int($rightLine) ? $rightLine : 0);

                return $lineOrder !== 0 ? $lineOrder : $left['method']->getName() <=> $right['method']->getName();
            });

            foreach ($candidates as $candidate) {
                $method = $candidate['method'];
                $testAttribute = $candidate['test'];
                $methodIdentity = $class->getShortName() . '::' . $method->getName();
                $name = $methodIdentity;

                if ($testAttribute !== null) {
                    try {
                        $test = $testAttribute->newInstance();
                    } catch (Throwable $exception) {
                        throw new DiscoveryError(
                            sprintf(
                                'Invalid #[Test] attribute on "%s::%s" in "%s": %s',
                                $class->getName(),
                                $method->getName(),
                                $relative,
                                $exception->getMessage(),
                            ),
                            0,
                            $exception,
                        );
                    }

                    if ($test->name !== null) {
                        if (trim($test->name) === '') {
                            throw new DiscoveryError(sprintf(
                                'The #[Test] name on "%s::%s" in "%s" cannot be empty.',
                                $class->getName(),
                                $method->getName(),
                                $relative,
                            ));
                        }

                        $name = $test->name;
                    }
                }

                $declarationFile = $method->getFileName();
                $declarationLine = $method->getStartLine();
                $definition = TestDefinition::forMethod(
                    $class->getName(),
                    $method->getName(),
                    $name,
                    $methodIdentity,
                    is_string($declarationFile) ? $declarationFile : null,
                    is_int($declarationLine) ? $declarationLine : null,
                );

                $datasetAttributes = $method->getAttributes(Dataset::class);

                if (count($datasetAttributes) > 1) {
                    throw new DiscoveryError(sprintf(
                        'Method "%s::%s" in "%s" uses #[Dataset] more than once.',
                        $class->getName(),
                        $method->getName(),
                        $relative,
                    ));
                }

                if ($datasetAttributes !== []) {
                    try {
                        $dataset = $datasetAttributes[0]->newInstance();
                    } catch (Throwable $exception) {
                        throw new DiscoveryError(
                            sprintf(
                                'Invalid #[Dataset] attribute on "%s::%s" in "%s": %s',
                                $class->getName(),
                                $method->getName(),
                                $relative,
                                $exception->getMessage(),
                            ),
                            0,
                            $exception,
                        );
                    }

                    /** @var array<int|string, array<int|string, mixed>> $rows */
                    $rows = [];

                    foreach ($dataset->cases as $caseKey => $row) {
                        if (!is_array($row)) {
                            throw new DiscoveryError(sprintf(
                                'Dataset row "%s" on "%s::%s" in "%s" must be an array of arguments.',
                                (string) $caseKey,
                                $class->getName(),
                                $method->getName(),
                                $relative,
                            ));
                        }

                        if (is_string($caseKey) && trim($caseKey) === '') {
                            throw new DiscoveryError(sprintf(
                                'Dataset case names on "%s::%s" in "%s" cannot be empty.',
                                $class->getName(),
                                $method->getName(),
                                $relative,
                            ));
                        }

                        $rows[$caseKey] = $row;
                    }

                    $definition->withDataset($rows);
                }

                $skipReason = $this->skipReason($class, $method, $relative);

                if ($skipReason !== null) {
                    $definition->skip($skipReason);
                }

                $classDefinitions[] = $definition;
            }

            if ($classDefinitions === []) {
                throw new DiscoveryError(sprintf(
                    'Class "%s" in "%s" does not declare any test method. Use a public test* method or #[Test].',
                    $class->getName(),
                    $relative,
                ));
            }

            foreach ($classDefinitions as $definition) {
                $definitions[] = $definition;
            }
        }

        if (!$hasConcreteTestCase && !$hasAbstractTestCase) {
            throw new DiscoveryError(sprintf(
                'Class-based test file "%s" does not declare a concrete %s subclass.',
                $relative,
                TestCase::class,
            ));
        }

        return $definitions;
    }

    /** @param ReflectionClass<object> $class */
    private function skipReason(ReflectionClass $class, ReflectionMethod $method, string $relative): ?string
    {
        $attributes = $method->getAttributes(Skip::class);

        if (count($attributes) > 1) {
            throw new DiscoveryError(sprintf(
                'Method "%s::%s" in "%s" uses #[Skip] more than once.',
                $class->getName(),
                $method->getName(),
                $relative,
            ));
        }

        if ($attributes === []) {
            $attributes = $class->getAttributes(Skip::class);

            if (count($attributes) > 1) {
                throw new DiscoveryError(sprintf(
                    'Class "%s" in "%s" uses #[Skip] more than once.',
                    $class->getName(),
                    $relative,
                ));
            }
        }

        if ($attributes === []) {
            return null;
        }

        try {
            $skip = $attributes[0]->newInstance();
        } catch (Throwable $exception) {
            throw new DiscoveryError(
                sprintf('Invalid #[Skip] attribute in "%s": %s', $relative, $exception->getMessage()),
                0,
                $exception,
            );
        }

        if (trim($skip->reason) === '') {
            throw new DiscoveryError(sprintf('The #[Skip] reason in "%s" cannot be empty.', $relative));
        }

        return $skip->reason;
    }

    /** @return list<string> */
    private function classNamesIn(string $file): array
    {
        $contents = file_get_contents($file);

        if (!is_string($contents)) {
            return [];
        }

        $tokens = token_get_all($contents);
        $classes = [];
        $namespace = '';
        $count = count($tokens);

        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];

            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = '';

                for ($next = $index + 1; $next < $count; $next++) {
                    $nextToken = $tokens[$next];

                    if (
                        is_array($nextToken)
                        && (
                            $nextToken[0] === T_STRING
                            || $nextToken[0] === T_NAME_QUALIFIED
                            || $nextToken[0] === T_NS_SEPARATOR
                        )
                    ) {
                        $namespace .= $nextToken[1];
                        continue;
                    }

                    if (in_array($nextToken, [';', '{'], true)) {
                        break;
                    }
                }

                continue;
            }

            if ($token[0] !== T_CLASS) {
                continue;
            }

            $previous = $this->previousMeaningfulToken($tokens, $index);

            if (is_array($previous) && ($previous[0] === T_NEW || $previous[0] === T_DOUBLE_COLON)) {
                continue;
            }

            for ($next = $index + 1; $next < $count; $next++) {
                $nextToken = $tokens[$next];

                if (
                    is_array($nextToken)
                    && (
                        $nextToken[0] === T_WHITESPACE
                        || $nextToken[0] === T_COMMENT
                        || $nextToken[0] === T_DOC_COMMENT
                    )
                ) {
                    continue;
                }

                if (is_array($nextToken) && $nextToken[0] === T_STRING) {
                    $classes[] = ltrim($namespace . '\\' . $nextToken[1], '\\');
                }

                break;
            }
        }

        return $classes;
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private function previousMeaningfulToken(array $tokens, int $index): array|string|null
    {
        for ($previous = $index - 1; $previous >= 0; $previous--) {
            $token = $tokens[$previous];

            if (
                is_array($token)
                && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)
            ) {
                continue;
            }

            return $token;
        }

        return null;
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
