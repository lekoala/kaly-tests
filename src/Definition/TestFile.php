<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use function array_pop;
use function count;
use function file_get_contents;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function str_ends_with;
use function str_starts_with;
use function strrpos;
use function substr;
use function token_get_all;

use const T_ABSTRACT;
use const T_ATTRIBUTE;
use const T_CLASS;
use const T_COMMENT;
use const T_CURLY_OPEN;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_DOUBLE_COLON;
use const T_EXTENDS;
use const T_FINAL;
use const T_FUNCTION;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NEW;
use const T_READONLY;
use const T_STRING;
use const T_USE;
use const T_WHITESPACE;

/** @internal */
final class TestFile
{
    public static function isFunctional(string $path): bool
    {
        return str_ends_with($path, '.test.php');
    }

    public static function isClassBased(string $path): bool
    {
        return !self::isFunctional($path) && str_ends_with($path, 'Test.php');
    }

    public static function isTest(string $path): bool
    {
        return self::isFunctional($path) || self::isClassBased($path);
    }

    public static function conventionDescription(): string
    {
        return 'files ending in ".test.php" or named "*Test.php"';
    }

    /**
     * Lexically recognizes a concrete test-case declaration with a local test
     * marker, without loading the file. This is only a selection hint for the
     * ambiguous `*Test.php` suffix: uncertain files must retain ordinary
     * source impact.
     */
    public static function looksLikeRunnableTestCase(string $file): bool
    {
        if (!is_file($file)) {
            return false;
        }

        $contents = file_get_contents($file);

        if (!is_string($contents)) {
            return false;
        }

        $lexemes = self::significantLexemes($contents);
        $count = count($lexemes);
        $depth = 0;
        /** @var list<int> $functionDepths */
        $functionDepths = [];
        $pendingFunction = false;

        for ($index = 0; $index < $count; $index++) {
            $lexeme = $lexemes[$index];

            if (is_string($lexeme)) {
                if ($lexeme === '{') {
                    $depth++;

                    if ($pendingFunction) {
                        $functionDepths[] = $depth;
                        $pendingFunction = false;
                    }
                } elseif ($lexeme === '}') {
                    $depth--;

                    while ($functionDepths !== [] && $depth < $functionDepths[count($functionDepths) - 1]) {
                        array_pop($functionDepths);
                    }
                } elseif ($lexeme === ';') {
                    $pendingFunction = false;
                }

                continue;
            }

            if ($lexeme[0] === T_CURLY_OPEN || $lexeme[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                continue;
            }

            if ($lexeme[0] === T_FUNCTION) {
                $previous = $lexemes[$index - 1] ?? null;
                $pendingFunction = !(is_array($previous) && $previous[0] === T_USE);
                continue;
            }

            if ($lexeme[0] !== T_CLASS || $functionDepths !== [] || !self::isConcreteDeclaration($lexemes, $index)) {
                continue;
            }

            $className = $lexemes[$index + 1] ?? null;

            if (!is_array($className) || $className[0] !== T_STRING) {
                continue;
            }

            $parentName = null;
            $openingBrace = null;

            for ($next = $index + 2; $next < $count; $next++) {
                $nextLexeme = $lexemes[$next];

                if ($nextLexeme === '{') {
                    $openingBrace = $next;
                    break;
                }

                if (is_array($nextLexeme) && $nextLexeme[0] === T_EXTENDS) {
                    $parent = $lexemes[$next + 1] ?? null;

                    if (
                        is_array($parent)
                        && in_array($parent[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                    ) {
                        $parentName = self::shortClassName($parent[1]);
                    }
                }
            }

            if ($openingBrace === null || $parentName === null || !str_ends_with($parentName, 'TestCase')) {
                continue;
            }

            if (self::classBodyDeclaresTest($lexemes, $openingBrace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Removes whitespace and comments while preserving PHP token types.
     *
     * @return list<array{0: int, 1: string, 2: int}|string>
     */
    private static function significantLexemes(string $contents): array
    {
        $lexemes = [];

        foreach (token_get_all($contents) as $lexeme) {
            if (
                is_array($lexeme)
                && in_array($lexeme[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ) {
                continue;
            }

            $lexemes[] = $lexeme;
        }

        return $lexemes;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $lexemes
     */
    private static function isConcreteDeclaration(array $lexemes, int $index): bool
    {
        for ($previous = $index - 1; $previous >= 0; $previous--) {
            $lexeme = $lexemes[$previous];

            if (!is_array($lexeme)) {
                return true;
            }

            if ($lexeme[0] === T_ABSTRACT) {
                return false;
            }

            if ($lexeme[0] === T_FINAL || $lexeme[0] === T_READONLY) {
                continue;
            }

            return $lexeme[0] !== T_NEW && $lexeme[0] !== T_DOUBLE_COLON;
        }

        return true;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $lexemes
     */
    private static function classBodyDeclaresTest(array $lexemes, int $openingBrace): bool
    {
        $depth = 1;
        $count = count($lexemes);
        $pendingTestAttribute = false;

        for ($index = $openingBrace + 1; $index < $count; $index++) {
            $lexeme = $lexemes[$index];

            if (is_string($lexeme)) {
                if ($lexeme === '{') {
                    $depth++;
                } elseif ($lexeme === '}') {
                    $depth--;

                    if ($depth === 0) {
                        return false;
                    }
                } elseif ($lexeme === ';') {
                    $pendingTestAttribute = false;
                }

                continue;
            }

            if ($lexeme[0] === T_CURLY_OPEN || $lexeme[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                continue;
            }

            if ($depth !== 1) {
                continue;
            }

            if ($lexeme[0] === T_FUNCTION) {
                if ($pendingTestAttribute) {
                    return true;
                }

                $methodName = $lexemes[$index + 1] ?? null;

                if (
                    is_array($methodName)
                    && $methodName[0] === T_STRING
                    && str_starts_with($methodName[1], 'test')
                ) {
                    return true;
                }

                continue;
            }

            if ($lexeme[0] !== T_ATTRIBUTE) {
                continue;
            }

            $attributeName = $lexemes[$index + 1] ?? null;

            if (
                is_array($attributeName)
                && in_array($attributeName[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && self::shortClassName($attributeName[1]) === 'Test'
            ) {
                $pendingTestAttribute = true;
            }
        }

        return false;
    }

    private static function shortClassName(string $name): string
    {
        $separator = strrpos($name, '\\');

        return $separator === false ? $name : substr($name, $separator + 1);
    }
}
