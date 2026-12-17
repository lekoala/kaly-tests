<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use function str_ends_with;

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
}
