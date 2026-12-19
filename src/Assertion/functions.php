<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Closure;
use Kaly\Tests\Assertion\AssertionFailure;
use Kaly\Tests\Assertion\Assertions;
use Kaly\Tests\Assertion\Check;

/**
 * Guarantee a condition required by the rest of the test.
 *
 * `expect()` verifies a property of a value; `ensure()` guarantees a plain PHP
 * predicate the remainder of the test relies on. Supporting analyzers narrow
 * the variables used in the condition after the call, exactly as they do for a
 * native `assert()`. The guarantee counts as one assertion, uses the ordinary
 * assertion mechanism regardless of `zend.assertions` and points at the test
 * line that called it.
 *
 * ```php
 * $appointment = $repository->find($id);
 *
 * ensure($appointment instanceof Appointment);
 *
 * expect($appointment->status)->toBe(Status::Confirmed);
 * ```
 *
 * @phpstan-assert true $condition
 */
// The condition is the asserted input itself, not a behavioral flag, mirroring native assert().
// @mago-expect lint:no-boolean-flag-parameter
function ensure(bool $condition, string $message = ''): void
{
    Assertions::increment();

    if (!$condition) {
        throw new AssertionFailure($message === '' ? 'Expected condition to be true.' : $message);
    }
}

/**
 * Run an assertion owned by another library.
 *
 * The callback throws `Kaly\Tests\Assertion\CheckFailure` when the check does
 * not hold; any other throwable is reported as an execution error. The check
 * counts as one assertion and its failure points at the test line that called
 * it, with the description as context.
 *
 * ```php
 * check('the response matches the OpenAPI contract', function () use ($validator): void {
 *     try {
 *         $validator->validate($operation, $response);
 *     } catch (ValidationFailed $exception) {
 *         throw new CheckFailure($exception->getMessage(), previous: $exception);
 *     }
 * });
 * ```
 */
function check(string $description, Closure $callback): void
{
    Check::run($description, $callback);
}
