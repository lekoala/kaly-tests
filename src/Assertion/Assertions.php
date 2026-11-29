<?php

declare(strict_types=1);

namespace Kaly\Tests\Assertion;

/**
 * Per-process assertion counter.
 *
 * The runner resets it before each case and reads it after the case. The DSL
 * never registers tests or resources globally.
 *
 * @internal
 */
final class Assertions
{
    private static int $count = 0;

    public static function increment(int $amount = 1): void
    {
        self::$count += $amount;
    }

    public static function count(): int
    {
        return self::$count;
    }

    public static function reset(): void
    {
        self::$count = 0;
    }
}
