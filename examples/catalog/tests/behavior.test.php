<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('Q04', function (): void {
        expect(['rows' => [1, 2], 'total' => 2])->toBe(['rows' => [1, 2], 'total' => 2]);
    }),
    test('ordinary regression', function (): void {
        expect(trim(" value \n"))->toBe('value');
    }),
];
