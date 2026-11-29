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

            foreach ($worker->takeInvalidationErrors() as $message) {
                $runtimeErrors[] = ['id' => '<worker>', 'message' => $message];
            }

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
        $invocation = new Invocation($this->resources, $case, $worker, $this->injector);
        $status = TestStatus::Passed;
        $message = '';
        $location = null;
        $assertions = 0;
        $resources = [];
        $acquisitionMs = 0.0;
        $testMs = 0.0;
        $cleanupMs = 0.0;

        Assertions::reset();

        try {
            $acquisitionStartedAt = hrtime(true);

            try {
                $arguments = $invocation->arguments();
            } catch (Throwable $exception) {
                Assertions::reset();
                throw $exception;
            } finally {
                $acquisitionMs = (hrtime(true) - $acquisitionStartedAt) / 1_000_000;
            }

            // Resource factories may assert for their own checks; only
            // assertions made by the test body define a risky test.
            Assertions::reset();

            $testStartedAt = hrtime(true);

            try {
                $invocation->invoke($plan->definition->callback(), $arguments);
            } catch (SkipSignal $signal) {
                // A dynamic skip is only meaningful from the scenario body;
                // an unavailable resource stays an error, see the outer catch.
                $status = TestStatus::Skipped;
                $message = $signal->getMessage();
            } finally {
                $testMs = (hrtime(true) - $testStartedAt) / 1_000_000;
                $assertions = Assertions::count();
            }

            if ($status === TestStatus::Passed && $assertions === 0) {
                $status = TestStatus::Risky;
                $message = 'No assertion was executed.';
            }
        } catch (AssertionFailure $exception) {
            $status = TestStatus::Failed;
            $message = $exception->getMessage();
            $location = $exception->location();
        } catch (SkipSignal $signal) {
            // Reached only from acquisition: a factory must not skip a suite.
            $status = TestStatus::Error;
            $message = 'skip() is not allowed during resource acquisition: ' . $signal->getMessage();
        } catch (Throwable $exception) {
            $status = TestStatus::Error;
            $message = sprintf('%s: %s', $exception::class, $exception->getMessage());
        } finally {
            // Capture the acquisitions before cleanup clears the container.
            $resources = $invocation->acquiredIds();
            $cleanupStartedAt = hrtime(true);
            $cleanupErrors = $invocation->cleanup();
            $cleanupMs = (hrtime(true) - $cleanupStartedAt) / 1_000_000;

            foreach ($cleanupErrors as $error) {
                // A cleanup failure always wins, including over a skip: it can
                // mean the isolation of the following cases is compromised.
                if ($status !== TestStatus::Failed && $status !== TestStatus::Error) {
                    $status = TestStatus::Error;
                }

                $message = trim($message . "\n" . $error);
            }
        }

        return new TestResult(
            $case->id,
            $status,
            $message,
            $assertions,
            max(0.0, (hrtime(true) - $startedAt) / 1_000_000),
            $acquisitionMs,
            $testMs,
            $cleanupMs,
            $resources,
            $location,
        );
    }
}
