<?php

declare(strict_types=1);

use Kaly\Tests\Examples\Price;
use Kaly\Tests\Examples\PriceCalculator;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('Price includes VAT', function (PriceCalculator $calculator): void {
        expect($calculator->total(100, 21))->toBe(121);
    }),

    test('Negative price is rejected', function (): void {
        expect(static fn () => new Price(-100))->toThrow(InvalidArgumentException::class);
    }),

    test('Totals by VAT rate', function (PriceCalculator $calculator, int $rate, int $expected): void {
        expect($calculator->total(100, $rate))->toBe($expected);
    })
        ->withNamed('21 percent', ['rate' => 21, 'expected' => 121])
        ->withNamed('zero percent', ['rate' => 0, 'expected' => 100]),
];
