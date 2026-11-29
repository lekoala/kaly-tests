<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Closure;
use Kaly\Di\Injector;
use Kaly\Tests\Definition\DiscoveredTest;
use Kaly\Tests\Definition\TestDefinition;
use Kaly\Tests\Execution\ForbiddenContainer;
use Kaly\Tests\Planning\Planner;
use Kaly\Tests\Resource\ResourceContainer;
use Kaly\Tests\Resource\ResourceDefinitions;

use function array_fill_keys;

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
        $plan = (new Planner($this->resources))->plan($test);
        $case = $plan->cases[0];

        $worker = ResourceContainer::worker($this->resources);
        $container = new ResourceContainer(
            $this->resources,
            array_fill_keys($case->resourceIds, true),
            $worker,
        );

        try {
            $arguments = [];

            foreach ($case->arguments as $argument) {
                $arguments[] = $argument->isResource
                    ? $container->get((string) $argument->value)
                    : $argument->value;
            }

            return (new Injector(new ForbiddenContainer()))->invoke($callback, ...$arguments);
        } finally {
            try {
                $container->release();
            } finally {
                $worker->release();
            }
        }
    }
}
