<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

use Kaly\Di\Injector;
use Kaly\Tests\Assertion\AssertionFailure;
use Kaly\Tests\Assertion\Assertions;
use Kaly\Tests\Planning\CasePlan;
use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Resource\ResourceContainer;
use Kaly\Tests\Resource\ResourceDefinitions;
use Throwable;

use function array_fill_keys;
use function hrtime;
use function max;
use function sprintf;
use function trim;

/** @internal */
final class Runner
{
    private readonly Injector $injector;

    public function __construct(private readonly ResourceDefinitions $resources)
    {
        $this->injector = new Injector(new ForbiddenContainer());
    }

    /**
     * @param list<TestPlan> $plans
     * @param (callable(TestResult): void)|null $progress
     */
    public function run(array $plans, ?callable $progress = null): RunResult
    {
        $startedAt = hrtime(true);
        $results = [];
        $worker = ResourceContainer::worker($this->resources);
        $workerResources = [];
        $runtimeErrors = [];

        try {
            foreach ($plans as $plan) {
                foreach ($plan->cases as $case) {
                    $result = $this->runCase($plan, $case, $worker);
                    $results[] = $result;

                    if ($progress !== null) {
                        $progress($result);
                    }
                }
            }
        } finally {
            $workerResources = $worker->acquiredIds();

            try {
                $worker->release();
            } catch (Throwable $exception) {
                $runtimeErrors[] = [
                    'id' => '<worker>',
                    'message' => 'Worker cleanup failed: ' . $exception->getMessage(),
                ];
            }
        }

        return new RunResult(
            $results,
            [],
            (hrtime(true) - $startedAt) / 1_000_000,
            $workerResources,
            $runtimeErrors,
        );
    }

    private function runCase(TestPlan $plan, CasePlan $case, ResourceContainer $worker): TestResult
    {
        if ($plan->skipReason !== null) {
            return new TestResult(
                $case->id,
                TestStatus::Skipped,
                $plan->skipReason,
            );
        }

        $startedAt = hrtime(true);
        Assertions::reset();

        $container = new ResourceContainer(
            $this->resources,
            array_fill_keys($case->resourceIds, true),
            $worker,
        );
        $status = TestStatus::Passed;
        $message = '';
        $acquisitionMs = 0.0;
        $testMs = 0.0;
        $cleanupMs = 0.0;

        try {
            $arguments = [];
            $acquisitionStartedAt = hrtime(true);

            try {
                foreach ($case->arguments as $argument) {
                    $arguments[] = $argument->isResource
                        ? $container->get((string) $argument->value)
                        : $argument->value;
                }
            } finally {
                $acquisitionMs = (hrtime(true) - $acquisitionStartedAt) / 1_000_000;
            }

            $testStartedAt = hrtime(true);

            try {
                $this->injector->invoke($plan->definition->callback(), ...$arguments);
            } finally {
                $testMs = (hrtime(true) - $testStartedAt) / 1_000_000;
            }

            if (Assertions::count() === 0) {
                $status = TestStatus::Risky;
                $message = 'No assertion was executed.';
            }
        } catch (AssertionFailure $exception) {
            $status = TestStatus::Failed;
            $message = $exception->getMessage();
        } catch (Throwable $exception) {
            $status = TestStatus::Error;
            $message = sprintf('%s: %s', $exception::class, $exception->getMessage());
        } finally {
            $cleanupStartedAt = hrtime(true);

            try {
                $container->release();
            } catch (Throwable $exception) {
                if ($status === TestStatus::Passed || $status === TestStatus::Risky) {
                    $status = TestStatus::Error;
                }

                $message = trim($message . "\nCleanup failed: " . $exception->getMessage());
                $worker->invalidateAfterCleanupFailure($exception);
            }

            $cleanupMs = (hrtime(true) - $cleanupStartedAt) / 1_000_000;
        }

        return new TestResult(
            $case->id,
            $status,
            $message,
            Assertions::count(),
            max(0.0, (hrtime(true) - $startedAt) / 1_000_000),
            $acquisitionMs,
            $testMs,
            $cleanupMs,
            $container->acquiredIds(),
        );
    }
}
