<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\WorkerContext;

use function count;
use function hrtime;

/** @internal */
final class Runner
{
    public function __construct(
        private readonly ResourceDefinitions $resources,
        private readonly ?WorkerContext $context = null,
    ) {}

    /**
     * @param list<TestPlan> $plans
     * @param (callable(TestResult): void)|null $progress
     * @param (callable(string): void)|null $caseStart
     */
    public function run(array $plans, ?callable $progress = null, ?callable $caseStart = null): RunResult
    {
        $startedAt = hrtime(true);
        $session = new WorkerSession($this->resources, $this->context);
        $results = [];

        try {
            $results = $session->runPlans($plans, $caseStart, $progress);

        } finally {
            $summary = $session->close();
        }

        $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
        $context = $session->context();

        return new RunResult(
            $results,
            [],
            $durationMs,
            $summary['workerResources'],
            $summary['runtimeErrors'],
            [],
            $context->run,
            [
                [
                    'id' => $context->id,
                    'pid' => $context->pid,
                    'cases' => count($results),
                    'durationMs' => $durationMs,
                    'busyMs' => $durationMs,
                    'idleMs' => 0.0,
                    'status' => $summary['runtimeErrors'] === [] ? 'completed' : 'error',
                    'exitCode' => 0,
                    'started' => true,
                ],
            ],
            $summary['resourceStats'],
        );
    }
}
