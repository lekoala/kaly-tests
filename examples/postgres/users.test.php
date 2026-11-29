<?php

declare(strict_types=1);

use Kaly\Tests\Examples\PostgresTransaction;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('inserts inside a PostgreSQL transaction', function (PostgresTransaction $transaction): void {
        expect($transaction->count())->toBe(0);

        $transaction->insert('alice');

        expect($transaction->count())->toBe(1);
    }),

    test('starts from the prepared state', function (PostgresTransaction $transaction): void {
        expect($transaction->count())->toBe(0);
    }),
];
