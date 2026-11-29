<?php

declare(strict_types=1);

namespace Kaly\Tests\Resource;

/**
 * Lifetime of a resource.
 *
 * Test resources are built and released for every case. Worker resources are
 * built once per run, shared by every case, and released at the end of the run:
 * a sequential run is a single worker. Sharing a worker resource shares its
 * mutable state, so the state that must be isolated belongs to a test-scope
 * resource composed on top of it.
 */
enum Scope: string
{
    case Test = 'test';
    case Worker = 'worker';
}
