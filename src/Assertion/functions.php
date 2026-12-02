<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Closure;
use Kaly\Tests\Assertion\Check;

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
