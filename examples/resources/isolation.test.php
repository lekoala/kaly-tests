<?php

declare(strict_types=1);

use Kaly\Tests\Examples\FrozenClock;
use Kaly\Tests\Examples\Renderer;
use Kaly\Tests\Examples\TempDirectory;
use Kaly\Tests\Examples\UserView;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('Frozen clock returns the fixed timestamp', function (FrozenClock $clock): void {
        expect($clock->now())->toBe('2026-01-01 12:00:00');
    }),

    test('Temporary directory receives a file', function (TempDirectory $directory): void {
        file_put_contents($directory->file('marker.txt'), 'ok');

        expect(file_get_contents($directory->file('marker.txt')))->toBe('ok');
        expect($directory->path)->toContain('kaly-tests-');
    }),

    test('User list displays names', function (Renderer $view): void {
        $html = $view->render('users/list', [
            'users' => [
                new UserView('Alice'),
                new UserView('Bob'),
            ],
        ]);

        expect($html)->toContain('Alice');
        expect($html)->toContain('Bob');
    }),
];
