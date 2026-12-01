<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

/** @internal */
final class TestResult
{
    /** @param list<string> $resources */
    public function __construct(
        public readonly string $id,
        public readonly TestStatus $status,
        public readonly string $message = '',
        public readonly int $assertions = 0,
        public readonly float $durationMs = 0.0,
        public readonly float $acquisitionMs = 0.0,
        public readonly float $testMs = 0.0,
        public readonly float $cleanupMs = 0.0,
        public readonly array $resources = [],
        public readonly ?string $location = null,
        public readonly ?int $workerId = null,
        public readonly bool $cacheHit = false,
        public readonly int $cachedAssertions = 0,
        public readonly float $cacheAvoidedMs = 0.0,
    ) {}
}
