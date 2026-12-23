<?php

declare(strict_types=1);

namespace Kaly\Tests\Resource;

use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * Manually controlled PSR-20 clock for deterministic time-dependent tests.
 *
 * The clock is frozen at its current instant: time only changes when the test
 * explicitly calls set() or advance(). Register it as a Test-scope resource
 * and expose the same instance through ClockInterface for application code.
 */
final class TestClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now) {}

    public function set(DateTimeImmutable $now): void
    {
        $this->now = $now;
    }

    public function advance(DateInterval $interval): void
    {
        $this->now = $this->now->add($interval);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
