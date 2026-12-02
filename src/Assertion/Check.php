<?php

declare(strict_types=1);

namespace Kaly\Tests\Assertion;

use Closure;

/**
 * The engine behind `Kaly\Tests\check()`.
 *
 * Lives in the assertion namespace on purpose: AssertionFailure locates its
 * caller by skipping this directory, so a failure still points at the test
 * line that called check(), not at this adapter.
 *
 * @internal
 */
final class Check
{
    public static function run(string $description, Closure $callback): void
    {
        Assertions::increment();

        try {
            $callback();
        } catch (CheckFailure $failure) {
            throw new AssertionFailure($failure->getMessage(), $description, $failure);
        }
    }
}
