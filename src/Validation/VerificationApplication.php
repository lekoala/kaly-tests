<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Planning\TestPlan;

/** @internal */
final class VerificationApplication
{
    /**
     * @param list<TestPlan> $plans
     * @param list<TestResult> $reusedResults
     * @param array<string, CaseFingerprint> $executedFingerprints
     */
    public function __construct(
        public readonly array $plans,
        public readonly array $reusedResults,
        public readonly array $executedFingerprints,
    ) {}
}
