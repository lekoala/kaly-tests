<?php

declare(strict_types=1);

use Kaly\Tests\Examples\Renderer;
use Kaly\Tests\Examples\TempDirectory;
use Kaly\Tests\Examples\UserView;
use Kaly\Tests\Resource\TestClock;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('Test clock starts frozen and advances explicitly', function (TestClock $clock): void {
        expect($clock->now()->format('Y-m-d\\TH:i:sP'))->toBe('2026-01-01T12:00:00+00:00');

        $clock->advance(new DateInterval('PT2H'));

        expect($clock->now()->format('Y-m-d\\TH:i:sP'))->toBe('2026-01-01T14:00:00+00:00');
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
