<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

use Kaly\Di\Injector;
use Kaly\Tests\Assertion\AssertionFailure;
use Kaly\Tests\Assertion\Assertions;
use Kaly\Tests\Definition\TestSource;
use Kaly\Tests\Planning\CasePlan;
use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Resource\ResourceContainer;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\WorkerContext;
use Throwable;

use function hrtime;
use function max;
use function sprintf;
use function trim;

/**
 * Owns one worker's persistent ResourceContainer across one or more units.
 *
 * Separating the worker lifetime from a unit of plans lets both sequential
 * runs and persistent parallel worker processes share the exact same case
 * execution, cleanup and resource accounting logic.
 *
 * @internal
 */
final class WorkerSession
{
    private readonly Injector $injector;

    private readonly ResourceContainer $worker;

    private readonly int $workerId;

    /** @var array<string, array{scope: string, acquisitions: int, acquisitionMs: float, cleanupMs: float}> */
    private array $resourceStats = [];

    private bool $closed = false;

    public function __construct(
        private readonly ResourceDefinitions $resources,
        ?WorkerContext $context = null,
    ) {
        $this->injector = new Injector(new ForbiddenContainer());
        $this->worker = ResourceContainer::worker($this->resources, $context);
        $resolvedContext = $this->worker->context();
        $this->workerId = $resolvedContext !== null ? $resolvedContext->id : 1;
    }

    public function context(): WorkerContext
    {
        $context = $this->worker->context();

        if ($context === null) {
            throw new \RuntimeException('WorkerSession has no WorkerContext.');
        }

        return $context;
    }

    /**
     * Executes one unit of plans without releasing Worker-scoped resources.
     *
     * @param list<TestPlan> $plans
     * @param (callable(string): void)|null $onCaseStart
     * @param (callable(TestResult): void)|null $onCaseResult
     * @return list<TestResult>
     */
    public function runPlans(
        array $plans,
        ?callable $onCaseStart = null,
        ?callable $onCaseResult = null,
    ): array {
        $results = [];

        foreach ($plans as $plan) {
            foreach ($plan->cases as $case) {
                if ($onCaseStart !== null) {
                    $onCaseStart($case->id);
                }

                $result = $this->runCase($plan, $case);
                $results[] = $result;

                if ($onCaseResult !== null) {
                    $onCaseResult($result);
                }
            }
        }

        return $results;
    }

    /**
     * Releases Worker-scoped resources and returns teardown diagnostics and stats.
     *
     * @return array{
     *   workerResources: list<string>,
     *   runtimeErrors: list<array{id: string, message: string}>,
     *   resourceStats: array<string, array{scope: string, acquisitions: int, acquisitionMs: float, cleanupMs: float}>
     * }
     */
    public function close(): array
    {
        if ($this->closed) {
            return [
                'workerResources' => [],
                'runtimeErrors' => [],
                'resourceStats' => $this->resourceStats,
            ];
        }

        $this->closed = true;
        $workerResources = $this->worker->acquiredIds();
        $runtimeErrors = [];

        try {
            $this->worker->release();
        } catch (Throwable $exception) {
            $runtimeErrors[] = [
                'id' => '<worker>',
                'message' => 'Worker cleanup failed: ' . $exception->getMessage(),
            ];
        }

        $this->mergeStats($this->worker->stats());

        return [
            'workerResources' => $workerResources,
            'runtimeErrors' => $runtimeErrors,
            'resourceStats' => $this->resourceStats,
        ];
    }

    private function runCase(TestPlan $plan, CasePlan $case): TestResult
    {
        $source = TestSource::fromDefinition($plan->definition, null);
        $definitionLocation = $source->declaration();
        $callbackLocation = $source->callback();

        if ($plan->skipReason !== null) {
            return new TestResult(
                $case->id,
                TestStatus::Skipped,
                $plan->skipReason,
                0,
                0.0,
                0.0,
                0.0,
                0.0,
                [],
                null,
                $this->workerId,
                definitionLocation: $definitionLocation,
                callbackLocation: $callbackLocation,
            );
        }

        $startedAt = hrtime(true);
        $invocation = new Invocation($this->resources, $case, $this->worker, $this->injector);
        $status = TestStatus::Passed;
        $message = '';
        $location = null;
        $assertions = 0;
        $resources = [];
        $acquisitionMs = 0.0;
        $testMs = 0.0;
        $cleanupMs = 0.0;
        $assertionFailureKind = 'resource-assertion';
        $skipMessagePrefix = 'skip() is not allowed during resource acquisition: ';
        $failureKind = null;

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

            $assertionFailureKind = null;
            $skipMessagePrefix = 'skip() is not allowed outside the test body: ';
            $callback = $plan->definition->createCallback();

            // Resource factories and test-case construction may contain
            // assertions; only assertions made by the test body define a
            // risky test.
            Assertions::reset();

            $testStartedAt = hrtime(true);
            $assertionFailureKind = 'test-assertion';

            try {
                $invocation->invoke($callback, $arguments);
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
            $failureKind = $assertionFailureKind;
        } catch (SkipSignal $signal) {
            // Reached outside the scenario body: neither a resource factory nor
            // test-case construction may skip a suite.
            $status = TestStatus::Error;
            $message = $skipMessagePrefix . $signal->getMessage();
        } catch (Throwable $exception) {
            $status = TestStatus::Error;
            $message = sprintf('%s: %s', $exception::class, $exception->getMessage());
        } finally {
            // Capture the acquisitions before cleanup clears the container.
            $resources = $invocation->acquiredIds();
            $cleanupStartedAt = hrtime(true);
            $cleanupErrors = $invocation->cleanup();
            $cleanupMs = (hrtime(true) - $cleanupStartedAt) / 1_000_000;
            $this->mergeStats($invocation->stats());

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
            $this->workerId,
            definitionLocation: $definitionLocation,
            callbackLocation: $callbackLocation,
            failureKind: $failureKind,
        );
    }

    /**
     * @param array<string, array{scope: string, acquisitions: int, acquisitionMs: float, cleanupMs: float}> $incoming
     */
    private function mergeStats(array $incoming): void
    {
        foreach ($incoming as $id => $entry) {
            if (!isset($this->resourceStats[$id])) {
                $this->resourceStats[$id] = $entry;

                continue;
            }

            $this->resourceStats[$id]['acquisitions'] += $entry['acquisitions'];
            $this->resourceStats[$id]['acquisitionMs'] += $entry['acquisitionMs'];
            $this->resourceStats[$id]['cleanupMs'] += $entry['cleanupMs'];
        }
    }
}
