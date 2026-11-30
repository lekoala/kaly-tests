<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Closure;
use Kaly\Di\Injector;
use Kaly\Tests\Definition\DiscoveredTest;
use Kaly\Tests\Definition\TestDefinition;
use Kaly\Tests\Execution\ForbiddenContainer;
use Kaly\Tests\Execution\Invocation;
use Kaly\Tests\Planning\Planner;
use Kaly\Tests\Planning\PlanningError;
use Kaly\Tests\Resource\ResourceContainer;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\ResourceException;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\WorkerContext;
use Throwable;

use function bin2hex;
use function getmypid;
use function implode;
use function random_bytes;

/**
 * Composes resources for a one-off callable, outside the test runner.
 *
 * This is the same planner and lifecycle as a test, without test() or expect().
 * Each invocation is its own worker: worker resources are built for the call
 * and released with the test resources when it returns or throws.
 */
final class Runtime
{
    public function __construct(private readonly ResourceDefinitions $resources) {}

    public function invoke(Closure $callback): mixed
    {
        $definition = new TestDefinition('runtime', $callback);
        $test = new DiscoveredTest('runtime', '<runtime>', $definition);

        try {
            $plan = (new Planner($this->resources))->plan($test);
        } catch (PlanningError $exception) {
            throw new ResourceException($exception->getMessage(), 0, $exception);
        }

        $case = $plan->cases[0];

        $pid = getmypid();
        $workerContext = new WorkerContext(
            new RunContext(bin2hex(random_bytes(8)), 'runtime', 1),
            1,
            $pid === false ? 0 : $pid,
        );
        $worker = ResourceContainer::worker($this->resources, $workerContext);
        $invocation = new Invocation(
            $this->resources,
            $case,
            $worker,
            new Injector(new ForbiddenContainer()),
        );

        $value = null;
        $primary = null;

        try {
            $arguments = $invocation->arguments();
            $value = $invocation->invoke($callback, $arguments);
        } catch (Throwable $exception) {
            $primary = $exception;
        }

        $cleanupErrors = $invocation->cleanup();

        try {
            $worker->release();
        } catch (Throwable $exception) {
            $cleanupErrors[] = 'Worker cleanup failed: ' . $exception->getMessage();
        }

        foreach ($worker->takeInvalidationErrors() as $error) {
            $cleanupErrors[] = $error;
        }

        if ($primary !== null) {
            if ($cleanupErrors === []) {
                throw $primary;
            }

            throw new ResourceException(
                'Invocation failed: ' . $primary::class . ': ' . $primary->getMessage()
                . '; cleanup also failed: ' . implode('; ', $cleanupErrors),
                0,
                $primary,
            );
        }

        if ($cleanupErrors !== []) {
            throw new ResourceException('Resource cleanup failed: ' . implode('; ', $cleanupErrors));
        }

        return $value;
    }
}
