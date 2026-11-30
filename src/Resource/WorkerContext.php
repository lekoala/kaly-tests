<?php

declare(strict_types=1);

namespace Kaly\Tests\Resource;

/**
 * Immutable metadata for one execution worker, injectable into resource factories.
 *
 * Available in parallel workers, sequential runs (worker 1) and Runtime::invoke().
 */
final readonly class WorkerContext
{
    public function __construct(
        public RunContext $run,
        public int $id,
        public int $pid,
    ) {}
}
