<?php

declare(strict_types=1);

use Kaly\Tests\Examples\FakeDatabase;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('Repository returns active users', function (FakeDatabase $database): void {
        $database->reset();
        $database->add('Alice', true);
        $database->add('Bob', false);

        expect($database->activeUsers())->toBe(1);
    }),
];
