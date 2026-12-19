<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use Kaly\Tests\Dataset;
use Kaly\Tests\Skip;
use Kaly\Tests\Test;
use Kaly\Tests\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

use function array_pop;
use function array_unique;
use function array_values;
use function class_exists;
use function count;
use function file_get_contents;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function realpath;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function token_get_all;
use function trim;
use function usort;

use const PHP_OS_FAMILY;
use const T_CLASS;
use const T_COMMENT;
use const T_CURLY_OPEN;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_DOUBLE_COLON;
use const T_FUNCTION;
use const T_NAME_QUALIFIED;
use const T_NEW;
use const T_NS_SEPARATOR;
use const T_STRING;
use const T_USE;
use const T_WHITESPACE;

/**
 * Translates class-based test files into ordinary test definitions.
 *
 * This is deliberately limited to PHP symbols and attributes: it is not a
 * plugin mechanism and it does not instantiate any test case.
 *
 * @internal
 */
final class ClassDiscovery
{
    /**
     * @param list<string> $classNames
     * @return list<TestDefinition>
     */
    public static function definitionsFromClasses(array $classNames, string $relative): array
    {
        $definitions = [];
        $hasConcreteTestCase = false;
        $hasAbstractTestCase = false;

        foreach ($classNames as $className) {
            // Conditional declarations are valid PHP, but may not exist in
            // the runtime branch that was just loaded. Only runtime symbols
            // can become tests.
            if (!class_exists($className, false)) {
                continue;
            }

            $class = new ReflectionClass($className);
            $inheritsTestCase = $class->isSubclassOf(TestCase::class);

            // TestCase is optional: the test* convention belongs to the
            // inheritance contract, while ordinary classes opt in per method
            // with #[Test]. A class without any #[Test] method and without
            // the inheritance contract is a helper, never a test class.
            $hasAttributedMethod = false;

            foreach ($class->getMethods() as $method) {
                if ($method->getAttributes(Test::class) !== []) {
                    $hasAttributedMethod = true;
                    break;
                }
            }

            if (!$inheritsTestCase && !$hasAttributedMethod) {
                continue;
            }

            if ($class->isAbstract()) {
                $hasAbstractTestCase = true;
                continue;
            }

            $hasConcreteTestCase = true;
            self::assertSupportedTestParents($class, $relative);
            $classDefinitions = [];
            $candidates = [];

            foreach ($class->getMethods() as $method) {
                $testAttributes = $method->getAttributes(Test::class);
                $isCandidate = $testAttributes !== []
                    || ($inheritsTestCase && str_starts_with($method->getName(), 'test'));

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
                $name = $class->getShortName() . '::' . $method->getName();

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
                    $method->getDeclaringClass()->getName(),
                    $method->getName(),
                    $name,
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

                $skipReason = self::skipReason($class, $method, $relative);

                if ($skipReason !== null) {
                    $definition->skip($skipReason);
                }

                $classDefinitions[] = $definition;
            }

            if ($classDefinitions === []) {
                $hint = $inheritsTestCase
                    ? 'Use a public test* method or #[Test].'
                    : 'The test* convention requires extending ' . TestCase::class . '; use #[Test] on public methods of ordinary classes.';

                throw new DiscoveryError(sprintf(
                    'Class "%s" in "%s" does not declare any test method. %s',
                    $class->getName(),
                    $relative,
                    $hint,
                ));
            }

            foreach ($classDefinitions as $definition) {
                $definitions[] = $definition;
            }
        }

        if (!$hasConcreteTestCase && $hasAbstractTestCase) {
            throw new DiscoveryError(sprintf(
                'Class-based test file "%s" declares only abstract test classes. Move shared contracts to a support file that does not follow the *Test.php convention, or keep a concrete implementation in the same file.',
                $relative,
            ));
        }

        if (!$hasConcreteTestCase) {
            throw new DiscoveryError(sprintf(
                'Class-based test file "%s" does not declare a concrete test class: expected a %s subclass or a class with #[Test] methods.',
                $relative,
                TestCase::class,
            ));
        }

        return $definitions;
    }

    /** @return list<string> */
    public static function classNamesIn(string $file): array
    {
        $contents = file_get_contents($file);

        if (!is_string($contents)) {
            return [];
        }

        $tokens = token_get_all($contents);
        $classes = [];
        $namespace = '';
        $depth = 0;
        /** @var list<int> $functionDepths */
        $functionDepths = [];
        $pendingFunction = false;
        $count = count($tokens);

        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];

            if (!is_array($token)) {
                $symbol = $token;

                if ($symbol === '{') {
                    $depth++;

                    if ($pendingFunction) {
                        $functionDepths[] = $depth;
                        $pendingFunction = false;
                    }
                } elseif ($symbol === '}') {
                    $depth--;

                    while ($functionDepths !== [] && $depth < $functionDepths[count($functionDepths) - 1]) {
                        array_pop($functionDepths);
                    }
                } elseif ($symbol === ';') {
                    $pendingFunction = false;
                }

                continue;
            }

            if ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                continue;
            }

            if ($token[0] === T_FUNCTION) {
                $previous = self::previousMeaningfulToken($tokens, $index);
                $pendingFunction = !(is_array($previous) && $previous[0] === T_USE);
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

            // Classes declared inside functions are runtime-local helpers,
            // even when that function happens to run while loading the file.
            if ($token[0] !== T_CLASS || $functionDepths !== []) {
                continue;
            }

            $previous = self::previousMeaningfulToken($tokens, $index);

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

        return array_values(array_unique($classes));
    }

    /** @param ReflectionClass<object> $class */
    private static function assertSupportedTestParents(ReflectionClass $class, string $relative): void
    {
        $testFile = $class->getFileName();
        $parent = $class->getParentClass();

        while ($parent instanceof ReflectionClass) {
            if ($parent->getName() === TestCase::class) {
                break;
            }

            $parentFile = $parent->getFileName();

            if (
                is_string($parentFile)
                && is_string($testFile)
                && TestFile::isClassBased($parentFile)
                && !self::sameFile($parentFile, $testFile)
            ) {
                throw new DiscoveryError(sprintf(
                    'Class-based test "%s" in "%s" inherits from "%s" declared in another *Test.php file. Shared test parents must be declared in the same file or in a support file that does not follow the *Test.php convention.',
                    $class->getName(),
                    $relative,
                    $parent->getName(),
                ));
            }

            $parent = $parent->getParentClass();
        }
    }

    private static function sameFile(string $left, string $right): bool
    {
        $realLeft = realpath($left);
        $realRight = realpath($right);
        $left = str_replace('\\', '/', $realLeft === false ? $left : $realLeft);
        $right = str_replace('\\', '/', $realRight === false ? $right : $realRight);

        return PHP_OS_FAMILY === 'Windows'
            ? strtolower($left) === strtolower($right)
            : $left === $right;
    }

    /** @param ReflectionClass<object> $class */
    private static function skipReason(ReflectionClass $class, ReflectionMethod $method, string $relative): ?string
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

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private static function previousMeaningfulToken(array $tokens, int $index): array|string|null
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
}
