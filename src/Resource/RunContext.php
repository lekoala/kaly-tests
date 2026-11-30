<?php

declare(strict_types=1);

namespace Kaly\Tests\Resource;

/**
 * Immutable metadata for one test run, injectable into resource factories.
 *
 * The run id is unique per invocation so concurrent runs can isolate their
 * external resources (such as database schemas or temporary directories).
 */
final readonly class RunContext
{
    public function __construct(
        public string $id,
        public string $composition,
        public int $workerCount,
    ) {}
}
