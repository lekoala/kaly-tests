<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

/** @internal */
final class CacheCounters
{
    public int $hits = 0;

    public int $misses = 0;

    public int $forced = 0;

    public int $ineligible = 0;

    public int $writes = 0;

    public int $corrupt = 0;

    public int $errors = 0;

    public int $unstable = 0;
}
