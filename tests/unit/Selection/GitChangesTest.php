<?php

declare(strict_types=1);

use Kaly\Tests\Selection\GitChanges;
use Kaly\Tests\SelfTest\TemporaryGitRepository;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class GitChangesTest extends TestCase
{
    public function testRecoveryValidationUsesTheSnapshotBytes(TemporaryGitRepository $repository): void
    {
        $repository->put('.gitattributes', "* text eol=lf\n");
        $repository->git(['add', '.gitattributes']);

        $file = $repository->root() . '/src/Shared/Util.php';
        $snapshot = (string) file_get_contents($file);
        file_put_contents($file, "<?php // unstaged edit\n");

        expect((new GitChanges())->canRestore($file, $snapshot))->toBeTrue();
        expect((new GitChanges())->canRestore($file, "<?php // different bytes\n"))->toBeFalse();
    }
}
