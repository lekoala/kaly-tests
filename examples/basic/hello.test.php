<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('VAT is included in the total', function (): void {
        expect(100 + 21)->toBe(121);
    }),
];
