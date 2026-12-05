<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\WorkerContext;
use Kaly\Tests\Validation\EnvironmentFingerprint;

use function count;
use function hrtime;

/** @internal */
final class Runner
{
    public function __construct(
        private readonly ResourceDefinitions $resources,
        private readonly ?WorkerContext $context = null,
        private readonly ?EnvironmentFingerprint $environmentProbe = null,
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

        $environmentBefore = [];
        $attested = [];

        if ($this->environmentProbe !== null) {
            $probe = $this->environmentProbe;
            $originalCaseStart = $caseStart;
            $originalProgress = $progress;
            $caseStart = static function (string $id) use ($probe, $originalCaseStart, &$environmentBefore): void {
                $environmentBefore[$id] = $probe->mutableValidationValue();

                if ($originalCaseStart !== null) {
                    $originalCaseStart($id);
                }
            };
            $progress = function (TestResult $result) use ($probe, $originalProgress, &$environmentBefore, &$attested): void {
                $copy = new TestResult(
                    $result->id,
                    $result->status,
                    $result->message,
                    $result->assertions,
                    $result->durationMs,
                    $result->acquisitionMs,
                    $result->testMs,
                    $result->cleanupMs,
                    $result->resources,
                    $result->location,
                    $result->workerId,
                    $result->evidenceReused,
                    $result->evidenceAssertions,
                    $result->evidenceAvoidedMs,
                    $result->evidenceSource,
                    $result->evidenceCommit,
                    $result->evidenceProducer,
                    $result->definitionLocation,
                    $result->callbackLocation,
                    $result->validationDatasetHash,
                    $environmentBefore[$result->id] ?? null,
                    $probe->mutableValidationValue(),
                    $result->failureKind,
                );
                $attested[$result->id] = $copy;

                if ($originalProgress !== null) {
                    $originalProgress($copy);
                }
            };
        }

        try {
            $results = $session->runPlans($plans, $caseStart, $progress);

            if ($this->environmentProbe !== null) {
                $results = array_map(static fn (TestResult $result): TestResult => $attested[$result->id] ?? $result, $results);
            }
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
