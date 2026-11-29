<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

use RuntimeException;

use function trim;

/**
 * The control signal behind the `skip()` function.
 *
 * It is internal: a test never catches it, and the runner only interprets it
 * from the body of a scenario, so a resource factory cannot hide an unavailable
 * environment behind a skip.
 *
 * @internal
 */
final class SkipSignal extends RuntimeException
{
    public function __construct(string $reason)
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('A skipped test requires a reason.');
        }

        parent::__construct($reason);
    }
}
