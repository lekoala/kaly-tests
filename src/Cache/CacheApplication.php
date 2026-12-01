<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Planning\TestPlan;

/** @internal */
final class CacheApplication
{
    /**
     * @param list<TestPlan> $plans
     * @param list<TestResult> $cachedResults
     * @param array<string, CaseFingerprint> $executedFingerprints
     */
    public function __construct(
        public readonly array $plans,
        public readonly array $cachedResults,
        public readonly array $executedFingerprints,
    ) {}
}
