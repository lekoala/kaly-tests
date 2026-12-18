<?php

declare(strict_types=1);

use Kaly\Tests\Dataset;
use Kaly\Tests\Selection\ChangedSelector;
use Kaly\Tests\Selection\GitChanges;
use Kaly\Tests\Selection\Selection;
use Kaly\Tests\SelfTest\TemporaryGitRepository;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

function selectSelfTestRepository(TemporaryGitRepository $repository): Selection
{
    return (new ChangedSelector($repository->config()))->select(
        (new GitChanges())->read($repository->root()),
        $repository->root(),
    );
}

final class ChangedSelectorTest extends TestCase
{
    public function testSharedModuleChangeSelectsItsConsumers(TemporaryGitRepository $repository): void
    {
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
    }

    public function testClassBasedTestFileChangeSelectsThatFile(TemporaryGitRepository $repository): void
    {
        $repository->put('tests/Object/ThingTest.php', "<?php // changed\n");

        $selection = selectSelfTestRepository($repository);

        expect($selection->fullRun)->toBeFalse();
        expect($selection->files())->toBe(['tests/Object/ThingTest.php']);
    }

    public function testNonTestSourceWithTestSuffixKeepsModuleImpact(TemporaryGitRepository $repository): void
    {
        $repository->put('src/Booking/PriceTest.php', <<<'PHP'
<?php

declare(strict_types=1);

final class PriceTest
{
}
PHP);

        $selection = selectSelfTestRepository($repository);

        expect($selection->fullRun)->toBeFalse();
        expect($selection->files())->toBe(['tests/Booking/Service.test.php']);
    }

    public function testForeignTestCaseOutsideInventoryRemainsIgnored(TemporaryGitRepository $repository): void
    {
        $repository->put('phpunit/ExternalTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ExternalTest extends TestCase
{
    public function testBehavior(): void
    {
    }
}
PHP);
        $repository->put('phpunit/AttributeTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AttributeTest extends TestCase
{
    #[\Kaly\Tests\Test]
    public function behavior(): void
    {
    }
}
PHP);
        $repository->put('phpunit/InterpolatedExternalTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class InterpolatedExternalTest extends TestCase
{
    public function interpolate(): void
    {
        $value = "{$replacement}";
    }

    public function testBehavior(): void
    {
    }
}
PHP);

        $selection = selectSelfTestRepository($repository);

        expect($selection->files())->toBe([]);
        expect($selection->fullRun)->toBeFalse();
        expect(implode(' ', $selection->warnings))->toContain('outside the configured test directories');
    }

    public function testAbstractTestCaseContractOutsideInventoryKeepsConservativeImpact(
        TemporaryGitRepository $repository,
    ): void {
        $repository->put('support/ContractTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\TestCase;

abstract class ContractTest extends TestCase
{
    public function testBehavior(): void
    {
    }
}
PHP);

        $selection = selectSelfTestRepository($repository);

        expect($selection->fullRun)->toBeTrue();
        expect(implode(' ', $selection->fullReasons))->toContain('unclassified change: support/ContractTest.php');
    }

    public function testFunctionScopedTestCaseWithInterpolationKeepsConservativeImpact(
        TemporaryGitRepository $repository,
    ): void {
        $repository->put('support/HelperTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

function helper(): object
{
    $value = "{$replacement}";

    class HelperTest extends TestCase
    {
        public function testBehavior(): void
        {
        }
    }

    return new HelperTest();
}
PHP);

        $selection = selectSelfTestRepository($repository);

        expect($selection->fullRun)->toBeTrue();
        expect(implode(' ', $selection->fullReasons))->toContain('unclassified change: support/HelperTest.php');
    }

    public function testPropertyTestAttributeDoesNotMakeSourceFileRunnable(
        TemporaryGitRepository $repository,
    ): void {
        $repository->put('src/Booking/PriceTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PriceTest extends TestCase
{
    #[\Kaly\Tests\Test]
    public string $value;
}
PHP);

        $selection = selectSelfTestRepository($repository);

        expect($selection->fullRun)->toBeFalse();
        expect($selection->files())->toBe(['tests/Booking/Service.test.php']);
    }

    #[Dataset([
        'existing readme' => ['path' => 'README.md'],
        'new documentation' => ['path' => 'docs/guide.md'],
    ])]
    public function testDocumentationOnlyChangesAreInert(TemporaryGitRepository $repository, string $path): void
    {
        $repository->put($path, "# Changed\n");

        $selection = selectSelfTestRepository($repository);

        expect($selection->files())->toBe([]);
        expect($selection->fullRun)->toBeFalse();
    }

    #[Dataset([
        'modified tracked file' => ['path' => 'tests/support.php'],
        'added support file' => ['path' => 'tests/more-support.php'],
    ])]
    public function testSupportFileChangesForceAFullRun(TemporaryGitRepository $repository, string $path): void
    {
        $repository->put($path, "<?php // changed\n");

        $selection = selectSelfTestRepository($repository);

        expect($selection->fullRun)->toBeTrue();
        expect(implode(' ', $selection->fullReasons))->toContain('test support file changed');
    }

    public function testSelectionIgnoresInheritedRepositoryLocationGitVariables(TemporaryGitRepository $repository): void
    {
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
    }
}
