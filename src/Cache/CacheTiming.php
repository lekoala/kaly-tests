<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

/** @internal */
final class CacheTiming
{
    public float $fingerprintMs = 0.0;

    public float $readMs = 0.0;

    public float $writeMs = 0.0;

    public float $avoidedMs = 0.0;
}
