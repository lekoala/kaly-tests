<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use InvalidArgumentException;

final readonly class Price
{
    public function __construct(public int $amount)
    {
        if ($amount < 0) {
            throw new InvalidArgumentException('A price cannot be negative.');
        }
    }
}
