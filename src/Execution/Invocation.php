<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

use Closure;
use Kaly\Di\Injector;
use Kaly\Tests\Planning\CasePlan;
use Kaly\Tests\Resource\ResourceContainer;
use Kaly\Tests\Resource\ResourceDefinitions;
use Throwable;

use function array_fill_keys;

/**
 * One-case invocation lifecycle shared by the runner and Runtime.
 *
 * It owns the Test-scope container and the argument composition. The caller
 * owns the worker lifetime and decides how to report the returned cleanup
 * messages.
 *
 * @internal
 */
final class Invocation
{
    private readonly ResourceContainer $container;

    public function __construct(
        ResourceDefinitions $definitions,
        private readonly CasePlan $case,
        private readonly ResourceContainer $worker,
        private readonly Injector $injector,
    ) {
        $this->container = new ResourceContainer(
            $definitions,
            array_fill_keys($case->resourceIds, true),
            $worker,
        );
    }

    /** @return list<mixed> */
    public function arguments(): array
    {
        $arguments = [];

        foreach ($this->case->arguments as $argument) {
            $arguments[] = $argument->isResource
                ? $this->container->get((string) $argument->value)
                : $argument->value;
        }

        return $arguments;
    }

    /** @param list<mixed> $arguments */
    public function invoke(Closure $callback, array $arguments): mixed
    {
        return $this->injector->invoke($callback, ...$arguments);
    }

    /**
     * Releases the Test-scope container and reports every cleanup failure.
     *
     * A Test cleanup failure invalidates the worker; a failed worker
     * invalidation may itself have produced a cleanup error. Both are returned
     * so the caller never silently drops the secondary error.
     *
     * @return list<string>
     */
    public function cleanup(): array
    {
        $errors = [];

        try {
            $this->container->release();
        } catch (Throwable $exception) {
            $errors[] = 'Test cleanup failed: ' . $exception->getMessage();
            $this->worker->invalidateAfterCleanupFailure($exception);
        }

        foreach ($this->worker->takeInvalidationErrors() as $error) {
            $errors[] = $error;
        }

        return $errors;
    }

    /** @return list<string> */
    public function acquiredIds(): array
    {
        return $this->container->acquiredIds();
    }

    /** @return array<string, array{scope: string, acquisitions: int, acquisitionMs: float, cleanupMs: float}> */
    public function stats(): array
    {
        return $this->container->stats();
    }
}
