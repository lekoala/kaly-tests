<?php

declare(strict_types=1);

namespace Kaly\Tests\Planning;

/** @internal */
final class PlanningResult
{
    /**
     * @param list<TestPlan> $plans
     * @param list<array{id: string, message: string}> $errors
     */
    public function __construct(
        public readonly array $plans,
        public readonly array $errors,
    ) {}
}
