<?php

declare(strict_types=1);

use Kaly\Tests\SelfTest\TemporaryGitRepository;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;
use function Kaly\Tests\TestSupport\create_temp_directory;
use function Kaly\Tests\TestSupport\remove_tree;

return [
    test('failed initialization removes the partial repository', function (): void {
        $parent = create_temp_directory('kaly-partial-parent');
        $root = $parent . '/repository';
        $exception = null;

        try {
            try {
                new TemporaryGitRepository($root, '/definitely/missing/git');
            } catch (RuntimeException $caught) {
                $exception = $caught;
            }

            expect($exception)->toBeInstanceOf(RuntimeException::class);
            expect(is_dir($root))->toBeFalse();
            expect($exception?->getMessage())->toContain('Cannot initialize temporary Git repository');
        } finally {
            remove_tree($parent);
        }
    }),
];
