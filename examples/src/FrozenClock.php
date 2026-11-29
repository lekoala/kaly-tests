<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

final class FrozenClock
{
    public function now(): string
    {
        return '2026-01-01 12:00:00';
    }
}
