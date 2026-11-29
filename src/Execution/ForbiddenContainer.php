<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

use LogicException;
use Psr\Container\ContainerInterface;

use function sprintf;

/**
 * Guard container for the invocation injector.
 *
 * The planner passes every argument explicitly. If the injector ever tries to
 * resolve something, that is an engine bug or an implicit fallback, and it
 * must fail loudly instead of using a default or null.
 *
 * @internal
 */
final class ForbiddenContainer implements ContainerInterface
{
    public function get(string $id): mixed
    {
        throw new LogicException(sprintf(
            'The engine attempted to resolve "%s" at invocation time. Every argument must be passed explicitly.',
            $id,
        ));
    }

    public function has(string $id): bool
    {
        throw new LogicException(sprintf(
            'The engine attempted to check "%s" at invocation time. Every argument must be passed explicitly.',
            $id,
        ));
    }
}
