<?php

declare(strict_types=1);

use Kaly\Tests\Selection\ChangedSelector;
use Kaly\Tests\Selection\GitChanges;
use Kaly\Tests\Selection\Selection;
use Kaly\Tests\SelfTest\TemporaryGitRepository;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;


function selectSelfTestRepository(TemporaryGitRepository $repository): Selection
{
    return (new ChangedSelector($repository->config()))->select(
        (new GitChanges())->read($repository->root()),
        [],
        $repository->root(),
    );
}

return [
    test('a shared module change selects its consumers', function (TemporaryGitRepository $repository): void {
        $repository->put('src/Shared/Util.php', "<?php // changed\n");

        $selection = selectSelfTestRepository($repository);
        $files = $selection->files();
        sort($files);

        expect($selection->fullRun)->toBeFalse();
        expect($files)->toBe([
            'tests/Billing/Invoice.test.php',
            'tests/Booking/Service.test.php',
            'tests/Shared/Util.test.php',
        ]);
    }),

    test('documentation-only changes are inert', function (TemporaryGitRepository $repository, string $path): void {
        $repository->put($path, "# Changed\n");

        $selection = selectSelfTestRepository($repository);

        expect($selection->files())->toBe([]);
        expect($selection->fullRun)->toBeFalse();
    })
        ->withDataset([
            'existing readme' => ['path' => 'README.md'],
            'new documentation' => ['path' => 'docs/guide.md'],
        ]),

    test('test support file changes force a full run', function (TemporaryGitRepository $repository, string $path): void {
        $repository->put($path, "<?php // changed\n");

        $selection = selectSelfTestRepository($repository);

        expect($selection->fullRun)->toBeTrue();
        expect(implode(' ', $selection->fullReasons))->toContain('test support file changed');
    })
        ->withDataset([
            'modified tracked file' => ['path' => 'tests/support.php'],
            'added support file' => ['path' => 'tests/more-support.php'],
        ]),

    test('selection ignores inherited repository-location Git variables', function (TemporaryGitRepository $repository): void {
        $repository->put('src/Shared/Util.php', "<?php // changed\n");
        $previous = [];

        foreach (['GIT_DIR', 'GIT_WORK_TREE'] as $name) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $repository->root() . '/missing-' . strtolower($name));
        }

        try {
            $selection = selectSelfTestRepository($repository);
        } finally {
            foreach ($previous as $name => $value) {
                if ($value === false) {
                    putenv($name);
                } else {
                    putenv($name . '=' . $value);
                }
            }
        }

        expect($selection->fullRun)->toBeFalse();
        expect($selection->files())->toContain('tests/Booking/Service.test.php');
    }),
];
