<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Closure;
use Kaly\Tests\Assertion\Expectation;
use Kaly\Tests\Assertion\ResponseExpectation;
use Psr\Http\Message\ResponseInterface;
use Kaly\Tests\Definition\TestDefinition;
use Kaly\Tests\Execution\SkipSignal;

use function array_map;
use function debug_backtrace;
use function is_int;
use function is_string;

use const DEBUG_BACKTRACE_IGNORE_ARGS;

function test(string $name, Closure $callback): TestDefinition
{
    $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
    /** @var array{file?: string, line?: int} $frame */
    $frame = $frames === [] ? [] : $frames[0];

    return new TestDefinition(
        $name,
        $callback,
        is_string($frame['file'] ?? null) ? $frame['file'] : null,
        is_int($frame['line'] ?? null) ? $frame['line'] : null,
    );
}

/**
 * Start an assertion chain.
 *
 * The optional context is prefixed to every failure message of the chain, so a
 * value can be named once instead of repeated in each assertion.
 *
 * @template TActual
 * @param TActual $actual
 * @return Expectation<TActual>
 */
function expect(mixed $actual, string $context = ''): Expectation
{
    return new Expectation($actual, $context);
}

/**
 * Start a PSR-7 response assertion chain.
 */
function expectResponse(ResponseInterface $response, string $context = ''): ResponseExpectation
{
    return new ResponseExpectation($response, $context);
}

/**
 * Apply a static skip to copies of the given definitions when requested.
 *
 * @param list<TestDefinition> $tests
 * @return list<TestDefinition>
 */
function skipIf(bool $condition, string $reason, array $tests): array
{
    if (!$condition) {
        return $tests;
    }

    return array_map(static fn(TestDefinition $test): TestDefinition => (clone $test)->skip($reason), $tests);
}

/**
 * Skip the current case at execution time and run its cleanup as usual.
 *
 * Use it when the decision depends on an acquired resource, such as a store
 * that does not support row-level locking. A skip that is known before
 * acquisition belongs to `TestDefinition::skip()`.
 */
function skip(string $reason): never
{
    throw new SkipSignal($reason);
}
