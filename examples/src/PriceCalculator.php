<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use function intdiv;

final class PriceCalculator
{
    public function total(int $net, int $vatRate): int
    {
        return $net + intdiv($net * $vatRate, 100);
    }
}
