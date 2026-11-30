<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use DateTimeImmutable;

interface Clock
{
    public function now(): DateTimeImmutable;
}
