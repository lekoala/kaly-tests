<?php

declare(strict_types=1);

namespace Kaly\Tests\Contracts\Selection;

use RuntimeException;
use Kaly\Tests\Selection\ChangedSelector;
use Kaly\Tests\Selection\GitChanges;
use Kaly\Tests\Selection\Selection;
use Kaly\Tests\Selection\SelectionConfig;
use Kaly\Tests\Selection\SelectionError;
use Kaly\Tests\Smoke\SmokeState;

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if (is_string($expectedAssertions) && ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: expected zend.assertions=' . $expectedAssertions . ', got ' . ini_get('zend.assertions') . "\n");

    exit(1);
}

echo 'Selection contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Harness.php';
require __DIR__ . '/Support.php';

register_shutdown_function(static function (): void {
    set_error_handler(static fn (): bool => true);

    foreach (SmokeState::$fixtures as $directory) {
        removePath($directory);
    }

    restore_error_handler();
});

function removePath(string $path): void
{
    if (is_file($path)) {
        chmod($path, 0o666);
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        removePath($path . '/' . $entry);
    }

    chmod($path, 0o777);
    rmdir($path);
}

function git(string $root, array $arguments): string
{
    $command = array_merge(['git', '-C', $root], $arguments);
    $errorFile = tempnam(sys_get_temp_dir(), 'kaly-git-');
    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']],
        $pipes,
    );

    if (!is_resource($process)) {
        unlink($errorFile);

        throw new RuntimeException('Cannot start Git.');
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    $stderr = (string) file_get_contents($errorFile);
    unlink($errorFile);

    if ($exit !== 0) {
        throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . $stderr);
    }

    return $stdout;
}

function put(string $root, string $path, string $content): void
{
    $absolute = $root . '/' . $path;
    $directory = dirname($absolute);

    if (!is_dir($directory)) {
        mkdir($directory, 0o777, true);
    }

    file_put_contents($absolute, $content);
}

/** @return array{0: string, 1: SelectionConfig} */
function repository(bool $withTests = false): array
{
    $root = sys_get_temp_dir() . '/kaly-selection-smoke-' . bin2hex(random_bytes(5));
    mkdir($root, 0o777, true);
    SmokeState::$fixtures[] = $root;

    git($root, ['init', '-b', 'main']);
    git($root, ['config', 'user.email', 'test@example.com']);
    git($root, ['config', 'user.name', 'Test']);
    git($root, ['config', 'commit.gpgsign', 'false']);

    put($root, 'src/Booking/Service.php', "<?php\n");
    put($root, 'src/Billing/Invoice.php', "<?php\n");
    put($root, 'src/Shared/Util.php', "<?php\n");
    put($root, 'tests/support.php', "<?php\n");
    put($root, 'templates/list.php', "<?php\n");
    put($root, 'README.md', "# Test\n");
    put($root, 'composer.lock', "{}\n");
    put($root, '.gitignore', ".kaly-tests/\n");

    if ($withTests) {
        put($root, 'tests/Booking/Service.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('booking passes', function (): void {
        expect(1)->toBe(1);
    }),
];
PHP);
        put($root, 'tests/Billing/Invoice.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('billing passes', function (): void {
        expect(1)->toBe(1);
    }),
];
PHP);
    } else {
        put($root, 'tests/Booking/Service.test.php', "<?php\n");
        put($root, 'tests/Booking/Other.test.php', "<?php\n");
        put($root, 'tests/Billing/Invoice.test.php', "<?php\n");
        put($root, 'tests/Shared/Util.test.php', "<?php\n");
        put($root, 'tests/View/List.test.php', "<?php\n");
    }

    put($root, 'tests/selection.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

return SelectionConfig::create()
    ->tests('tests')
    ->map('templates/', 'tests/View/')
    ->module('Booking', 'Shared')
    ->module('Billing', 'Shared');
PHP);

    git($root, ['add', '-A']);
    git($root, ['commit', '-m', 'init']);

    /** @var SelectionConfig $config */
    $config = require $root . '/tests/selection.php';

    return [$root, $config];
}

function select(string $root, SelectionConfig $config, ?string $ref = null): Selection
{
    return (new ChangedSelector($config))->select((new GitChanges())->read($root, $ref), $root);
}

/** @return array{0: string, 1: SelectionConfig} */
function mappedRepository(): array
{
    $root = sys_get_temp_dir() . '/kaly-selection-smoke-' . bin2hex(random_bytes(5));
    mkdir($root, 0o777, true);
    SmokeState::$fixtures[] = $root;

    git($root, ['init', '-b', 'main']);
    git($root, ['config', 'user.email', 'test@example.com']);
    git($root, ['config', 'user.name', 'Test']);
    git($root, ['config', 'commit.gpgsign', 'false']);

    put($root, 'src/Knowledge/Scanner.php', "<?php\n");
    put($root, 'src/Agent/Pipeline.php', "<?php\n");
    put($root, 'src/Orphan/Thing.php', "<?php\n");
    put($root, 'suites/Knowledge/Scanner.test.php', "<?php\n");
    put($root, 'suites/Agent/Pipeline.test.php', "<?php\n");
    put($root, 'README.md', "# Test\n");

    git($root, ['add', '-A']);
    git($root, ['commit', '-m', 'init']);

    $config = SelectionConfig::create()
        ->tests('suites')
        ->map('src/Knowledge', 'suites/Knowledge')
        ->map('src/Agent', 'suites/Agent')
        ->map('src/Orphan', 'suites/Orphan')
        ->module('Agent', 'Knowledge');

    return [$root, $config];
}

/** @return array{exit: int, stdout: string, stderr: string} */
function cli(string $root, array $arguments): array
{
    $mainRoot = dirname(__DIR__, 2);
    $command = array_merge([PHP_BINARY, $mainRoot . '/bin/kaly-tests'], $arguments);
    $errorFile = tempnam(sys_get_temp_dir(), 'kaly-cli-');
    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']],
        $pipes,
        $root,
    );

    if (!is_resource($process)) {
        unlink($errorFile);

        throw new RuntimeException('Cannot start kaly-tests.');
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    $stderr = (string) file_get_contents($errorFile);
    unlink($errorFile);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

// ---------------------------------------------------------------------------
// Direct selection
// ---------------------------------------------------------------------------

[$root, $config] = repository();
check(select($root, $config)->isEmpty(), 'A clean workspace selects no tests.');
check(!select($root, $config)->fullRun, 'A clean workspace does not force a full run.');

$monorepo = sys_get_temp_dir() . '/kaly-selection-monorepo-' . bin2hex(random_bytes(5));
mkdir($monorepo . '/sub/src', 0o777, true);
SmokeState::$fixtures[] = $monorepo;
git($monorepo, ['init', '-b', 'main']);
git($monorepo, ['config', 'user.email', 'test@example.com']);
git($monorepo, ['config', 'user.name', 'Test']);
git($monorepo, ['config', 'commit.gpgsign', 'false']);
git($monorepo, ['config', 'diff.relative', 'true']);
put($monorepo, 'sub/src/Booking.php', "<?php
");
git($monorepo, ['add', '-A']);
git($monorepo, ['commit', '-m', 'base']);
put($monorepo, 'sub/src/Booking.php', "<?php // changed
");
git($monorepo, ['add', '-A']);
git($monorepo, ['commit', '-m', 'change']);
$relativeChanges = (new GitChanges())->read($monorepo . '/sub', 'HEAD~1');
check(
    in_array('src/Booking.php', array_map(static fn ($change): string => $change->path, $relativeChanges), true),
    'A relative Git diff still yields project-relative monorepo changes.',
);

git($monorepo, ['config', 'core.fsmonitor', 'sh -c "echo called > fsmonitor-called"']);
(new GitChanges())->read($monorepo . '/sub');
check(!is_file($monorepo . '/fsmonitor-called'), 'Selection disables Git filesystem-monitor hooks.');

put($root, 'src/Booking/Service.php', "<?php // changed\n");
$selection = select($root, $config);
checkSame(['tests/Booking/Other.test.php', 'tests/Booking/Service.test.php'], $selection->files, 'A Booking source change selects Booking tests.');
check(!$selection->fullRun, 'A known module does not force a full run.');

git($root, ['add', 'src/Booking/Service.php']);
$selection = select($root, $config);
checkSame(['tests/Booking/Other.test.php', 'tests/Booking/Service.test.php'], $selection->files, 'A staged change is selected.');
check(!$selection->fullRun, 'A staged change keeps the narrow selection.');

put($root, 'tests/Booking/New.test.php', "<?php\n");
$selection = select($root, $config);
checkContains('tests/Booking/New.test.php', implode(',', $selection->files), 'An untracked test file is selected.');

[$root, $config] = repository();
put($root, 'other/stray.test.php', "<?php\n");
$selection = select($root, $config);
check($selection->isEmpty(), 'A test file outside the configured test directories is not selected.');
checkContains('outside the configured test directories', implode(' ', $selection->warnings), 'The stray test file is reported.');

[$root, $config] = repository();
put($root, 'src/Booking/PriceTest.php', <<<'PHP'
<?php

declare(strict_types=1);

final class PriceTest
{
}
PHP);
$selection = select($root, $config);
checkSame(['tests/Booking/Other.test.php', 'tests/Booking/Service.test.php'], $selection->files, 'An ordinary source class ending in Test.php keeps its module impact.');
check(!$selection->fullRun, 'The ordinary Test.php source class does not force a full run.');

[$root, $config] = repository();
put($root, 'phpunit/ExternalTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ExternalTest extends TestCase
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
$selection = select($root, $config);
check($selection->isEmpty(), 'A recognizable foreign test case outside the configured test directories is not selected.');
checkContains('outside the configured test directories', implode(' ', $selection->warnings), 'The foreign test file is reported.');

[$root, $config] = repository();
put($root, 'support/ContractTest.php', <<<'PHP'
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
$selection = select($root, $config);
check($selection->fullRun, 'An abstract TestCase contract ending in Test.php keeps its conservative support impact.');
checkContains('unclassified change: support/ContractTest.php', implode(' ', $selection->fullReasons), 'The abstract Test.php support contract is not silently dropped.');

[$root, $config] = repository();
put($root, 'support/HelperTest.php', <<<'PHP'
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
$selection = select($root, $config);
check($selection->fullRun, 'A function-scoped class after interpolation keeps its conservative support impact.');
checkContains('unclassified change: support/HelperTest.php', implode(' ', $selection->fullReasons), 'The function-scoped Test.php helper is not silently dropped.');

[$root, $config] = repository();
put($root, 'src/Booking/PriceTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PriceTest extends TestCase
{
    #[\Kaly\Tests\Test]
    public string $value;
}
PHP);
$selection = select($root, $config);
checkSame(['tests/Booking/Other.test.php', 'tests/Booking/Service.test.php'], $selection->files, 'A Test attribute on a property does not make a source file runnable.');
check(!$selection->fullRun, 'The property-attributed Test.php source class does not force a full run.');

[$root, $config] = repository();
mkdir($root . '/docs');
git($root, ['mv', 'tests/Booking/Service.test.php', 'docs/Service.php']);
$selection = select($root, $config);
checkContains('tests/Booking/Other.test.php', implode(',', $selection->files), 'A test file renamed to a non-test file keeps its old module selected.');

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('tests')
    ->module('Booking', 'Shared')
    ->module('Booking', 'Billing');
put($root, 'src/Shared/Util.php', "<?php // changed\n");
$selection = select($root, $config);
checkContains('tests/Booking/Service.test.php', implode(',', $selection->files), 'Repeated module() calls keep every dependency.');
checkContains('tests/Shared/Util.test.php', implode(',', $selection->files), 'The shared module still selects its own tests.');

git($root, ['add', 'src/Shared/Util.php']);
git($root, ['commit', '-m', 'update shared module']);
git($root, ['rm', '-r', 'src/Shared']);
$selection = select($root, $config);
checkContains('tests/Booking/Service.test.php', implode(',', $selection->files), 'A deleted dependency module still propagates consumer impact.');
checkContains('tests/Shared/Util.test.php', implode(',', $selection->files), 'A deleted dependency module keeps its own logical impact.');

git($root, ['reset', '--hard']);
git($root, ['rm', '-r', 'src']);
$selection = select($root, $config);
checkContains('tests/Booking/Service.test.php', implode(',', $selection->files), 'Deleting the whole module root still propagates consumer impact.');
checkContains('tests/Shared/Util.test.php', implode(',', $selection->files), 'Deleting the whole module root keeps logical module impact.');

[$root] = repository();
put($root, 'src/Orphan/Mapper.php', "<?php\n");
put($root, 'src/Orphan/Service.php', "<?php\n");
git($root, ['add', 'src/Orphan']);
git($root, ['commit', '-m', 'add orphan module']);
$config = SelectionConfig::create()
    ->tests('tests')
    ->map('src/Orphan/Mapper.php', 'tests/Booking/Service.test.php');
put($root, 'src/Orphan/Service.php', "<?php // unmapped sibling\n");
$selection = select($root, $config);
check($selection->fullRun, 'An unrelated nested map cannot stand in for an unmapped module change.');

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('tests')
    ->moduleRoot('modules')
    ->module('Booking', 'Shared')
    ->module('Billing', 'Shared');
put($root, 'modules/Booking/Service.php', "<?php\n");
put($root, 'modules/Billing/Invoice.php', "<?php\n");
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'add configurable module fixtures']);
put($root, 'modules/Shared/Util.php', "<?php // changed\n");
$selection = select($root, $config);
checkContains('tests/Shared/Util.test.php', implode(',', $selection->files), 'A configurable module root selects the changed module tests.');
checkContains('tests/Booking/Service.test.php', implode(',', $selection->files), 'A configurable module root selects transitive consumers.');
check(!$selection->fullRun, 'A configurable module root does not force a full run for a known module.');
put($root, 'src/Shared/Util.php', "<?php // old root\n");
$oldRootSelection = select($root, $config);
check($oldRootSelection->fullRun, 'The former src root is unclassified once moduleRoot is configured.');

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('tests')
    ->moduleRoot('modules')
    ->map('modules/Booking', 'tests/View')
    ->module('Booking');
put($root, 'modules/Booking/Page.php', "<?php // changed\n");
$selection = select($root, $config);
checkSame(['tests/Booking/Other.test.php', 'tests/Booking/Service.test.php', 'tests/View/List.test.php'], $selection->files, 'An explicit module map adds to the conventional module impact.');
git($root, ['add', 'modules/Booking/Page.php']);
git($root, ['commit', '-m', 'add module file']);
git($root, ['mv', 'modules/Booking/Page.php', 'modules/Booking/Renamed.php']);
$selection = select($root, $config);
checkSame(['tests/Booking/Other.test.php', 'tests/Booking/Service.test.php', 'tests/View/List.test.php'], $selection->files, 'A rename inside one module selects the union of its additive impacts.');
check(!$selection->fullRun, 'A rename inside one module does not force a full run.');

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->map('0', 'tests/View');
put($root, '0', "<?php // zero-named mapped input\n");
git($root, ['add', '0']);
git($root, ['commit', '-m', 'add zero-named input']);
git($root, ['mv', '0', 'tests/Moved.test.php']);
$selection = select($root, $config);
checkContains('tests/Moved.test.php', implode(',', $selection->files), 'A rename to a test file selects the new path.');
checkContains('tests/View/List.test.php', implode(',', $selection->files), 'A zero-named old path keeps its mapped impact.');

[$root] = repository();
put($root, 'modules/Shared/Util.php', "<?php\n");
put($root, 'modules/Booking/Domain/Service.php', "<?php\n");
put($root, 'modules/Booking/Service.php', "<?php\n");
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'add module map fixtures']);
$config = SelectionConfig::create()
    ->tests('tests')
    ->moduleRoot('modules')
    ->map('modules/Booking/Domain', 'tests/View/')
    ->map('modules/Booking/Service.php', 'tests/Billing/Invoice.test.php')
    ->module('Booking', 'Shared');
put($root, 'modules/Shared/Util.php', "<?php // shared impact probe\n");
$selection = select($root, $config);
checkSame(
    [
        'tests/Billing/Invoice.test.php',
        'tests/Booking/Other.test.php',
        'tests/Booking/Service.test.php',
        'tests/Shared/Util.test.php',
        'tests/View/List.test.php',
    ],
    $selection->files,
    'Dependency propagation includes file-level and directory-level maps inside a consumer module.',
);
check(!$selection->fullRun, 'Nested consumer module maps do not force a full run.');

[$root, $config] = repository();
put($root, 'templates/list.php', "<?php // changed\n");
$selection = select($root, $config);
checkSame(['tests/View/List.test.php'], $selection->files, 'A mapped template selects the mapped tests.');
check(!$selection->fullRun, 'A mapped template does not force a full run.');

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('./tests//')
    ->map('.\\templates\\\\', 'tests//View/')
    ->invalidateOn('./config//app.php');
put($root, 'templates/list.php', "<?php // canonical alias changed\n");
$selection = select($root, $config);
checkSame(['tests/View/List.test.php'], $selection->files, 'Canonical map aliases select the same tests as canonical paths.');
check(!$selection->fullRun, 'A canonical mapped alias does not widen the run.');
put($root, 'config/app.php', "<?php // invalidated\n");
$selection = select($root, $config);
check($selection->fullRun, 'A canonical invalidation-path alias still forces a full run.');

try {
    SelectionConfig::create()->tests('');
    check(false, 'An empty test directory is rejected.');
} catch (SelectionError $exception) {
    check(str_contains($exception->getMessage(), 'test directory path cannot be empty'), 'The empty test-directory error is explicit.');
}

try {
    SelectionConfig::create()->invalidateOn('');
    check(false, 'An empty invalidation path is rejected.');
} catch (SelectionError $exception) {
    check(str_contains($exception->getMessage(), 'invalidation path cannot be empty'), 'The empty invalidation-path error is explicit.');
}

try {
    SelectionConfig::create()->map('', 'tests');
    check(false, 'An empty map source is rejected.');
} catch (SelectionError $exception) {
    check(str_contains($exception->getMessage(), 'requires both a source and a target path'), 'The empty map-path error is explicit.');
}
checkSame(['tests'], SelectionConfig::create()->tests()->testDirectories(), 'Calling tests() without arguments keeps the default inventory.');

$workspaceInventoryRoot = makeTempDir('kaly-selection-root-');
put($workspaceInventoryRoot, 'root.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('works', function (): void {
        \Kaly\Tests\expect(1)->toBe(1);
    }),
];
PHP);
$result = cli($workspaceInventoryRoot, ['--tests=.']);
checkSame(0, $result['exit'], 'A workspace-root test inventory runs successfully.');
checkContains('root.test.php::works', $result['stdout'], 'The workspace-root inventory discovers root-level tests.');

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->map('.', 'tests/View');
put($root, 'templates/list.php', "<?php // changed through root map\n");
$selection = select($root, $config);
checkSame(['tests/View/List.test.php'], $selection->files, 'A workspace-root map matches workspace-relative changes.');

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->map('src/Booking', '.');
put($root, 'src/Booking/Service.php', "<?php // changed through root target\n");
$selection = select($root, $config);
checkSame(5, count($selection->files), 'A workspace-root map target selects the whole inventory.');

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->invalidateOn('.');
put($root, 'README.md', "# Documentation\n");
$selection = select($root, $config);
check($selection->fullRun, 'A workspace-root invalidation path forces a full run even for documentation.');

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->moduleRoot('.');
put($root, 'Booking/Service.php', "<?php // module at workspace root\n");
$selection = select($root, $config);
checkContains('tests/Booking/Service.test.php', implode(',', $selection->files), 'A workspace-root module root uses first-level directories as modules.');
check(!$selection->fullRun, 'A workspace-root module does not fall back to a full run.');

$invalidWorkspacePaths = ['/tmp/outside', '../outside', 'src/../../outside', 'C:\\outside', '//server/share'];
foreach ($invalidWorkspacePaths as $invalidWorkspacePath) {
    foreach ([
        static fn (string $path): SelectionConfig => SelectionConfig::create()->tests($path),
        static fn (string $path): SelectionConfig => SelectionConfig::create()->map($path, 'tests'),
        static fn (string $path): SelectionConfig => SelectionConfig::create()->invalidateOn($path),
        static fn (string $path): SelectionConfig => SelectionConfig::create()->moduleRoot($path),
    ] as $configureInvalidPath) {
        try {
            $configureInvalidPath($invalidWorkspacePath);
            check(false, 'A selection path outside the workspace is rejected: ' . $invalidWorkspacePath);
        } catch (SelectionError $exception) {
            check(str_contains($exception->getMessage(), 'inside the workspace'), 'The outside-workspace error is explicit: ' . $invalidWorkspacePath);
        }
    }
}

foreach (['', ' Booking', 'Booking ', 'Booking/Admin', 'Booking\\Admin', '.', '..'] as $invalidModule) {
    try {
        SelectionConfig::create()->module($invalidModule);
        check(false, 'An invalid module name is rejected.');
    } catch (SelectionError $exception) {
        check(str_contains($exception->getMessage(), 'module name'), 'The invalid module-name error is explicit.');
    }
}

try {
    SelectionConfig::create()->module('Booking', '');
    check(false, 'An empty module dependency is rejected.');
} catch (SelectionError $exception) {
    check(str_contains($exception->getMessage(), 'dependency name'), 'The empty module-dependency error is explicit.');
}

try {
    SelectionConfig::create()->module('Booking', 'Booking');
    check(false, 'A module self-dependency is rejected.');
} catch (SelectionError $exception) {
    check(str_contains($exception->getMessage(), 'depend on itself'), 'The module self-dependency error is explicit.');
}

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->module('booking', 'Shared');
put($root, 'src/Shared/Util.php', "<?php // case probe\n");

try {
    select($root, $config);
    check(false, 'A case-mismatched module reference is rejected.');
} catch (SelectionError $exception) {
    check(str_contains($exception->getMessage(), 'Unknown module reference'), 'The case-mismatched module error is explicit.');
    check(str_contains($exception->getMessage(), 'booking'), 'The case-mismatched module name is reported.');
}

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->map('src/Booking', 'tests/Custom')->module('booking', 'Shared');
put($root, 'tests/Custom/Consumer.test.php', "<?php\n");
git($root, ['add', 'tests/Custom/Consumer.test.php']);
git($root, ['commit', '-m', 'add custom consumer test']);
put($root, 'src/Shared/Util.php', "<?php // mapped case probe\n");

try {
    select($root, $config);
    check(false, 'A case-mismatched mapped module reference is rejected.');
} catch (SelectionError $exception) {
    check(str_contains($exception->getMessage(), 'Unknown module reference'), 'The mapped case-mismatched module error is explicit.');
}

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->module('Booking', 'Shard');
put($root, 'src/Shared/Util.php', "<?php // invalid dependency probe\n");

try {
    select($root, $config);
    check(false, 'An unknown module dependency is rejected.');
} catch (SelectionError $exception) {
    check(str_contains($exception->getMessage(), 'Unknown module reference'), 'The unknown module-dependency error is explicit.');
    check(str_contains($exception->getMessage(), 'Shard'), 'The unknown module-dependency name is reported.');
}

[$root] = repository();
put($root, 'src/2025/Service.php', "<?php\n");
put($root, 'src/2026/Consumer.php', "<?php\n");
put($root, 'tests/2025/Service.test.php', "<?php\n");
put($root, 'tests/2026/Consumer.test.php', "<?php\n");
git($root, ['add', 'src/2025', 'src/2026', 'tests/2025', 'tests/2026']);
git($root, ['commit', '-m', 'add numeric modules']);
$config = SelectionConfig::create()->tests('tests')->module('2025', 'Shared')->module('2026', '2025');
put($root, 'src/Shared/Util.php', "<?php // numeric module probe\n");
$selection = select($root, $config);
checkContains('tests/2025/Service.test.php', implode(',', $selection->files), 'A numeric module name participates in dependency selection.');
checkContains('tests/2026/Consumer.test.php', implode(',', $selection->files), 'Numeric module dependencies remain transitive.');

[$root, $config] = repository();
put($root, 'src/Booking/README.md', "# Booking notes\n");
$selection = select($root, $config);
check($selection->isEmpty(), 'Module-owned documentation without an explicit impact edge is inert.');
check(!$selection->fullRun, 'Module-owned documentation does not force a full run.');

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('tests')
    ->map('templates/', 'tests/View/')
    ->map('templates/', 'tests/Billing/');
put($root, 'templates/list.php', "<?php // changed\n");
$selection = select($root, $config);
checkContains('tests/View/List.test.php', implode(',', $selection->files), 'The first map target is selected.');
checkContains('tests/Billing/Invoice.test.php', implode(',', $selection->files), 'Every additional map target is selected.');
check(!$selection->fullRun, 'Multiple maps for one source do not force a full run.');

[$root] = repository();
put($root, 'resources/views/mail/welcome.md', "# Welcome\n");
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'mail view']);
put($root, 'resources/views/mail/welcome.md', "# Welcome updated\n");
$config = SelectionConfig::create()
    ->tests('tests')
    ->map('resources/views/', 'tests/View/');
$selection = select($root, $config);
checkContains('tests/View/List.test.php', implode(',', $selection->files), 'A mapped Markdown asset selects its mapped tests.');
check(!$selection->fullRun, 'A mapped Markdown asset does not force a full run.');

git($root, ['reset', '--hard']);
git($root, ['rm', 'resources/views/mail/welcome.md']);
$selection = select($root, $config);
checkSame(['tests/View/List.test.php'], $selection->files, 'A deleted mapped Markdown asset selects its mapped tests.');
check(!$selection->fullRun, 'A deleted mapped Markdown asset does not force a full run.');

git($root, ['reset', '--hard']);
mkdir($root . '/docs');
git($root, ['mv', 'resources/views/mail/welcome.md', 'docs/welcome.md']);
$selection = select($root, $config);
checkSame(['tests/View/List.test.php'], $selection->files, 'A mapped Markdown asset renamed into an ignored path keeps its old impact.');
check(!$selection->fullRun, 'A mapped Markdown rename does not force a full run when its impact is known.');

git($root, ['reset', '--hard']);
git($root, ['mv', 'resources/views/mail/welcome.md', 'resources/views/mail/hello.md']);
$selection = select($root, $config);
checkSame(['tests/View/List.test.php'], $selection->files, 'A renamed mapped Markdown asset selects the union of its old and new impacts.');
check(!$selection->fullRun, 'A renamed mapped Markdown asset does not force a full run.');

git($root, ['reset', '--hard']);
git($root, ['rm', 'README.md']);
$selection = select($root, $config);
check($selection->isEmpty(), 'A deleted unmapped document selects nothing.');
check(!$selection->fullRun, 'A deleted unmapped document remains inert.');

[$root] = repository();
put($root, 'tests/README.md', "# Test notes\n");
$selection = select($root, $config);
check($selection->isEmpty(), 'Unmapped Markdown inside the test inventory remains inert documentation.');
check(!$selection->fullRun, 'Unmapped test documentation does not force a full run.');

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('tests')
    ->map('tests/fixtures/', 'tests/View/');
put($root, 'tests/fixtures/list.md', "# Render fixture\n");
$selection = select($root, $config);
checkSame(['tests/View/List.test.php'], $selection->files, 'A mapped Markdown fixture inside the test inventory selects its mapped tests.');
check(!$selection->fullRun, 'A mapped Markdown fixture inside the test inventory does not force a full run.');

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('tests')
    ->map('fixtures/', 'tests/View/');
put($root, 'fixtures/view.test.php', "<?php // fixture input\n");
git($root, ['add', 'fixtures/view.test.php']);
git($root, ['commit', '-m', 'add test fixture input']);
put($root, 'fixtures/view.test.php', "<?php // changed fixture input\n");
$selection = select($root, $config);
checkSame(['tests/View/List.test.php'], $selection->files, 'A modified mapped test-looking fixture selects its mapped tests.');
check(!$selection->fullRun, 'A modified mapped test-looking fixture does not force a full run.');

git($root, ['reset', '--hard']);
git($root, ['rm', 'fixtures/view.test.php']);
$selection = select($root, $config);
checkSame(['tests/View/List.test.php'], $selection->files, 'A deleted mapped test-looking fixture selects its mapped tests.');
check(!$selection->fullRun, 'A deleted mapped test-looking fixture does not force a full run.');

[$root] = repository();
put($root, 'src/Booking/Other.test.php', "<?php\n");
put($root, 'src/Booking/Service.test.php', "<?php\n");
put($root, 'src/Billing/Invoice.test.php', "<?php\n");
put($root, 'src/View/List.test.php', "<?php\n");
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'add colocated module tests']);
$config = SelectionConfig::create()
    ->tests('src')
    ->map('src/Booking', 'src/View/')
    ->module('Billing', 'Booking');
put($root, 'src/Booking/Service.php', "<?php // colocated module probe\n");
$selection = select($root, $config);
checkSame(
    [
        'src/Billing/Invoice.test.php',
        'src/Booking/Other.test.php',
        'src/Booking/Service.test.php',
        'src/View/List.test.php',
    ],
    $selection->files,
    'A mapped module source below a source-colocated inventory keeps conventional and consumer impact.',
);
check(!$selection->fullRun, 'A mapped module source below a source-colocated inventory does not force a full run.');

[$root] = repository();
put($root, 'templates/mail.md', "# Mail\n");
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'mail template']);
put($root, 'templates/mail.md', "# Mail updated\n");
$config = SelectionConfig::create()
    ->tests('tests')
    ->map('templates/', 'tests/Missing/');
$selection = select($root, $config);
check($selection->fullRun, 'A mapped Markdown asset with an empty target widens the selection.');
checkContains('mapped target has no tests: tests/Missing', implode(' ', $selection->fullReasons), 'The empty mapped target is explicit.');

git($root, ['add', '-A']);
git($root, ['commit', '-m', 'update markdown template']);
put($root, 'templates/mail.txt', "Mail template\n");
$config = SelectionConfig::create()
    ->tests('tests')
    ->map('templates/', 'tests/Missing/');
$selection = select($root, $config);
check($selection->fullRun, 'A missing general-source mapping widens even without a valid sibling.');
checkContains('mapped target has no tests: tests/Missing', implode(' ', $selection->fullReasons), 'The missing general-source mapping is explicit.');

put($root, 'tests/View/Mail.test.php', "<?php
");
$config = SelectionConfig::create()
    ->tests('tests')
    ->map('templates/', 'tests/View/')
    ->map('templates/', 'tests/Missing/');
$selection = select($root, $config);
check($selection->fullRun, 'A missing sibling mapping widens even when another mapping selects a test.');
checkContains('mapped target has no tests: tests/Missing', implode(' ', $selection->fullReasons), 'The missing sibling mapping remains explicit.');

$root = sys_get_temp_dir() . '/kaly-selection-custom-' . bin2hex(random_bytes(5));
mkdir($root, 0o777, true);
SmokeState::$fixtures[] = $root;
git($root, ['init', '-b', 'main']);
git($root, ['config', 'user.email', 'test@example.com']);
git($root, ['config', 'user.name', 'Test']);
git($root, ['config', 'commit.gpgsign', 'false']);
put($root, 'src/Booking/Service.php', "<?php\n");
put($root, 'src/Reporting/Report.php', "<?php\n");
put($root, 'spec/Booking/Booking.test.php', "<?php\n");
put($root, 'spec/Booking/Other.test.php', "<?php\n");
put($root, 'spec/Reporting/Report.test.php', "<?php\n");
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'custom test directory']);
$config = SelectionConfig::create()
    ->tests('spec')
    ->map('src/Reporting/', 'spec/Reporting/')
    ->module('Reporting', 'Booking');
put($root, 'src/Booking/Service.php', "<?php // changed\n");
$selection = select($root, $config);
checkContains('spec/Booking/Booking.test.php', implode(',', $selection->files), 'A custom test directory keeps the changed module tests.');
checkContains('spec/Reporting/Report.test.php', implode(',', $selection->files), 'A custom test directory keeps the consumer tests.');
check(!$selection->fullRun, 'A custom test directory with selected consumers does not force a full run.');

git($root, ['checkout', '--', 'src/Booking/Service.php']);
unlink($root . '/spec/Booking/Other.test.php');
$selection = select($root, $config);
checkContains('spec/Booking/Booking.test.php', implode(',', $selection->files), 'A deleted test in a custom directory selects its module.');

[$root] = repository();
$moduleMapSource = 'src/Booking';
$config = SelectionConfig::create()
    ->tests('tests')
    ->map($moduleMapSource, 'tests/Booking/Other.test.php');
unlink($root . '/tests/Booking/Other.test.php');
$selection = select($root, $config);
checkContains('tests/Booking/Service.test.php', implode(',', $selection->files), 'A deleted test selects its surviving module siblings rather than its own mapped path.');
check(!$selection->fullRun, 'A deleted mapped test file does not require a full run when siblings remain.');

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('tests')
    ->map($moduleMapSource, 'tests/Custom');
put($root, 'tests/Custom/Coverage.test.php', "<?php\n");
git($root, ['add', 'tests/Custom/Coverage.test.php']);
git($root, ['commit', '-m', 'add custom module coverage']);
unlink($root . '/tests/Booking/Other.test.php');
$selection = select($root, $config);
checkContains('tests/Booking/Service.test.php', implode(',', $selection->files), 'A deleted test keeps its conventional module siblings.');
checkContains('tests/Custom/Coverage.test.php', implode(',', $selection->files), 'A deleted test keeps surviving explicit module coverage.');

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('tests')
    ->map($moduleMapSource, 'tests/Missing')
    ->module('Booking', 'Shared');
put($root, 'src/Shared/Util.php', "<?php // missing consumer target\n");
$selection = select($root, $config);
check($selection->fullRun, 'A missing explicit consumer test target widens the selection.');
checkContains('consumer module target has no tests: tests/Missing', implode(' ', $selection->fullReasons), 'The missing consumer target is explicit.');

[$root, $config] = mappedRepository();
put($root, 'src/Knowledge/Scanner.php', "<?php // changed\n");
$selection = select($root, $config);
checkSame(
    ['suites/Agent/Pipeline.test.php', 'suites/Knowledge/Scanner.test.php'],
    $selection->files,
    'A mapped module change selects its mapped tests and its declared consumers.',
);
checkContains(
    'module dependency Agent -> Knowledge',
    implode(',', $selection->reasons['suites/Agent/Pipeline.test.php'] ?? []),
    'The mapped consumer reason is explicit.',
);
check(!$selection->fullRun, 'A mapped module with tests and consumers does not force a full run.');
git($root, ['checkout', '--', 'src/Knowledge/Scanner.php']);

put($root, 'src/Agent/Pipeline.php', "<?php // changed\n");
$selection = select($root, $config);
checkSame(['suites/Agent/Pipeline.test.php'], $selection->files, 'A mapped consumer change selects only its own tests.');
check(!$selection->fullRun, 'A mapped consumer does not force a full run.');
git($root, ['checkout', '--', 'src/Agent/Pipeline.php']);

put($root, 'src/Orphan/Thing.php', "<?php // changed\n");
$selection = select($root, $config);
check($selection->fullRun, 'A mapped source with no tests or consumers forces a full run.');
checkContains('mapped target has no tests: suites/Orphan', implode(' ', $selection->fullReasons), 'The missing mapped target is reported.');
git($root, ['checkout', '--', 'src/Orphan/Thing.php']);

put($root, 'src/Unmapped/Thing.php', "<?php // changed\n");
$selection = select($root, $config);
check($selection->fullRun, 'An unmapped source module with no tests or consumers forces a full run.');
checkContains('source module has no tests or consumers', implode(' ', $selection->fullReasons), 'The unmapped module is reported.');

[$root, $config] = repository();
put($root, 'tests/Support/CacheContractTestCase.php', "<?php\n");
put($root, 'tests/MemoryCacheTest.php', "<?php\n");
put($root, 'tests/RedisCacheTest.php', "<?php\n");
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'add object contract fixtures']);
put($root, 'tests/Support/CacheContractTestCase.php', "<?php // changed contract\n");
$selection = select($root, $config);
check($selection->fullRun, 'A changed object test support contract forces a full run.');
checkContains('test support file changed: tests/Support/CacheContractTestCase.php', implode(' ', $selection->fullReasons), 'The changed object contract is reported as support.');
check(in_array('tests/MemoryCacheTest.php', $selection->files, true), 'The conservative object contract selection includes the first implementation.');
check(in_array('tests/RedisCacheTest.php', $selection->files, true), 'The conservative object contract selection includes the second implementation.');

[$root, $config] = repository();
mkdir($root . '/docs');
git($root, ['mv', 'tests/support.php', 'docs/support.php']);
$selection = select($root, $config);
check($selection->fullRun, 'A support file renamed out of the test directory forces a full run.');
checkContains('test support file changed', implode(' ', $selection->fullReasons), 'The moved support file is reported.');

[$root, $config] = repository(true);
unlink($root . '/.gitignore');
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'drop gitignore']);
put($root, '.kaly-tests/local-state.json', "{\"version\":1,\"failed\":[]}\n");
$selection = select($root, $config);
check($selection->isEmpty(), 'An untracked local state file selects no tests.');
check(!$selection->fullRun, 'Local engine state is ignored by selection.');

[$root, $config] = repository();
put($root, 'composer.lock', "{}\n// changed\n");
$selection = select($root, $config);
check($selection->fullRun, 'A lock file forces a full run.');

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->invalidateOn('config/');
put($root, 'config/rules.md', "# Rules\n");
$selection = select($root, $config);
check($selection->fullRun, 'An explicit invalidation wins over the documentation exclusion.');
checkContains('invalidated by config/rules.md', implode(' ', $selection->fullReasons), 'The invalidation reason is explicit.');

[$root, $config] = repository();
mkdir($root . '/docs');
git($root, ['mv', 'composer.lock', 'docs/composer.md']);
$selection = select($root, $config);
check($selection->fullRun, 'Renaming an invalidation file into documentation forces a full run.');
checkContains('invalidated by composer.lock', implode(' ', $selection->fullReasons), 'The old invalidation path is reported.');

[$root, $config] = repository();
put($root, 'scripts/tool.sh', "#!/bin/sh\n");
$selection = select($root, $config);
check($selection->fullRun, 'An unclassified change forces a full run.');
checkContains('scripts/tool.sh', implode(' ', $selection->unclassified), 'The unclassified path is reported.');

[$root, $config] = repository();
unlink($root . '/src/Booking/Service.php');
$selection = select($root, $config);
checkSame(['tests/Booking/Other.test.php', 'tests/Booking/Service.test.php'], $selection->files, 'A deleted source file selects the impact of its old path.');
check(!$selection->fullRun, 'A deleted source file does not force a full run when its impact is known.');

[$root, $config] = repository();
git($root, ['mv', 'src/Booking/Service.php', 'src/Billing/Service.php']);
$selection = select($root, $config);
checkSame(['tests/Billing/Invoice.test.php', 'tests/Booking/Other.test.php', 'tests/Booking/Service.test.php'], $selection->files, 'A renamed source file selects the union of both module impacts.');
check(!$selection->fullRun, 'A renamed source file does not force a full run when both impacts are known.');

[$root, $config] = repository();
git($root, ['mv', 'src/Booking/Service.php', 'tests/Booking/FromSource.test.php']);
$selection = select($root, $config);
checkSame(['tests/Booking/FromSource.test.php', 'tests/Booking/Other.test.php', 'tests/Booking/Service.test.php'], $selection->files, 'A source file renamed to a test file selects the union of both impacts.');
check(!$selection->fullRun, 'A source file renamed to a test file does not force a full run.');

[$root, $config] = repository();
git($root, ['mv', 'tests/Booking/Service.test.php', 'tests/Booking/Renamed.test.php']);
$selection = select($root, $config);
checkSame(['tests/Booking/Renamed.test.php'], $selection->files, 'A renamed test file selects the new path.');
check(!$selection->fullRun, 'A renamed test file does not force a full run.');

$monorepo = sys_get_temp_dir() . '/kaly-monorepo-smoke-' . bin2hex(random_bytes(5));
mkdir($monorepo, 0o777, true);
SmokeState::$fixtures[] = $monorepo;
git($monorepo, ['init', '-b', 'main']);
git($monorepo, ['config', 'user.email', 'test@example.com']);
git($monorepo, ['config', 'user.name', 'Test']);
git($monorepo, ['config', 'commit.gpgsign', 'false']);
put($monorepo, 'project/src/Booking/Service.php', "<?php\n");
put($monorepo, 'project/tests/Booking/Service.test.php', "<?php\n");
put($monorepo, 'project/tests/Booking/Other.test.php', "<?php\n");
git($monorepo, ['add', '-A']);
git($monorepo, ['commit', '-m', 'init']);

$project = $monorepo . '/project';
$monoConfig = SelectionConfig::create()->tests('tests');
mkdir($monorepo . '/outside');

git($monorepo, ['mv', 'project/src/Booking/Service.php', 'outside/Service.php']);
$selection = select($project, $monoConfig);
checkSame(['tests/Booking/Other.test.php', 'tests/Booking/Service.test.php'], $selection->files, 'A source rename out of the project selects the old path impact.');
check(!$selection->fullRun, 'An outgoing source rename does not force a full run when its old impact is known.');

git($monorepo, ['reset', '--hard']);
put($monorepo, 'outside/Incoming.php', "<?php\n");
git($monorepo, ['add', '-A']);
git($monorepo, ['commit', '-m', 'outside file']);
git($monorepo, ['mv', 'outside/Incoming.php', 'project/src/Booking/Incoming.php']);
$selection = select($project, $monoConfig);
check(!$selection->fullRun, 'A source rename into the project is an addition.');
checkContains('tests/Booking/Service.test.php', implode(',', $selection->files), 'The incoming rename selects the module tests.');

git($monorepo, ['reset', '--hard']);
git($monorepo, ['mv', 'project/src/Booking/Service.php', 'project/src/Booking/Renamed.php']);
$selection = select($project, $monoConfig);
checkSame(['tests/Booking/Other.test.php', 'tests/Booking/Service.test.php'], $selection->files, 'A source rename inside one module selects its module tests.');
check(!$selection->fullRun, 'A source rename inside one module does not force a full run.');

git($monorepo, ['reset', '--hard']);
git($monorepo, ['mv', 'project/tests/Booking/Other.test.php', 'outside/Other.test.php']);
$selection = select($project, $monoConfig);
check(!$selection->fullRun, 'A test file renamed out of the project is a deletion.');
checkSame(['tests/Booking/Service.test.php'], $selection->files, 'The remaining module test is selected after the outgoing test rename.');

[$root, $config] = repository();
put($root, 'src/Billing/Invoice.php', "<?php // committed\n");
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'billing']);
$selection = select($root, $config, 'HEAD~1');
checkSame(['tests/Billing/Invoice.test.php'], $selection->files, '--changed=REF reads committed changes since the merge base.');

// ---------------------------------------------------------------------------
// CLI integration
// ---------------------------------------------------------------------------

[$root, $config] = repository(true);
put($root, 'src/Booking/Service.php', "<?php // changed\n");
$result = cli($root, ['plan', '--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'CLI plan --changed exits successfully.');
checkContains('Changed:', $result['stderr'], 'CLI --changed prints changed files on stderr.');
checkContains('tests/Booking/Service.test.php', $result['stdout'], 'CLI --changed prints selected files.');
checkContains('booking passes', $result['stdout'], 'CLI --changed plans the selected definition.');

$result = cli($root, ['--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'CLI --changed runs the selected tests.');
checkContains('PASSED', $result['stdout'], 'CLI --changed reports the execution.');
checkContains('(partial: --changed)', $result['stdout'], 'The verdict names a changed selection as partial.');

git($root, ['reset', '--hard']);
$result = cli($root, ['plan', '--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'CLI --changed with a clean workspace exits successfully.');
checkContains('No tests selected (no_workspace_changes)', $result['stdout'], 'CLI --changed reports an empty selection with its reason.');

[$root] = repository(true);
put($root, 'tests/selection.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

return SelectionConfig::create()
    ->tests('tests')
    ->invalidateOn('config/');
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'config invalidation']);
put($root, 'config/rules.md', "# Rules\n");
$result = cli($root, ['plan', '--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'An invalidated documentation path plans successfully.');
checkContains('Full run: yes', $result['stderr'], 'An invalidated documentation path forces a full run.');
check(!str_contains($result['stdout'], 'No tests selected'), 'The invalidated run is not an empty selection.');
$result = cli($root, ['--tests=tests', '--changed']);
check(!str_contains($result['stdout'], 'partial:'), 'A changed selection widened to a full run is not reported as partial.');

[$root] = repository(true);
put($root, 'tests/selection.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

return SelectionConfig::create()
    ->tests('tests', 'extra')
    ->map('templates/', 'tests/View/')
    ->module('Booking', 'Shared')
    ->module('Billing', 'Shared');
PHP);
put($root, 'extra/Booking/Extra.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('extra booking passes', function (): void {
        expect(1)->toBe(1);
    }),
];
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'extra test directory']);

put($root, 'extra/Booking/Extra.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('extra booking passes', function (): void {
        expect(2)->toBe(2);
    }),
];
PHP);
$result = cli($root, ['plan', '--changed']);
checkContains('extra booking passes', $result['stdout'], 'Without --tests the configured extra directory is selected.');
git($root, ['reset', '--hard']);

$result = cli($root, ['--tests=tests']);
checkSame(0, $result['exit'], 'A restricted full run exits successfully.');
checkContains('booking passes', $result['stdout'], 'The restricted full run executes the configured tests directory.');
check(!str_contains($result['stdout'], 'extra booking passes'), 'The restricted full run ignores the other configured directory.');

put($root, 'extra/Booking/Extra.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('extra booking passes', function (): void {
        expect(3)->toBe(3);
    }),
];
PHP);
$result = cli($root, ['plan', '--tests=tests', '--changed']);
check(!str_contains($result['stdout'], 'extra booking passes'), '--tests restricts the changed inventory.');
checkContains('outside the configured test directories', $result['stderr'], 'The excluded test file is reported.');
git($root, ['reset', '--hard']);

[$root] = repository(true);
put($root, 'src/Booking/Service.php', "<?php // changed\n");
$result = cli($root, ['plan', '--tests=tests/Booking', '--changed']);
checkContains('Selected: 1 test file(s)', $result['stderr'], '--tests=tests/Booking selects the module file.');
checkContains('module Booking', $result['stderr'], 'Module conventions are inherited from tests/selection.php.');
check(!str_contains($result['stderr'], 'Full run: yes'), 'The Booking restriction is not a project full run.');
checkContains('booking passes', $result['stdout'], 'The Booking plan is printed.');
check(!str_contains($result['stdout'], 'billing passes'), 'The Booking restriction excludes other modules.');

$result = cli($root, ['--tests=tests/Booking']);
checkSame(0, $result['exit'], 'A nested --tests directory runs successfully.');
checkContains('booking passes', $result['stdout'], 'A nested --tests directory executes its tests.');
check(!str_contains($result['stdout'], 'billing passes'), 'A nested --tests directory excludes other modules.');

put($root, 'src/Billing/Invoice.php', "<?php // changed\n");
$result = cli($root, ['plan', '--tests=tests/Booking', '--changed']);
checkContains('Full run: yes', $result['stderr'], 'A change outside the restricted inventory widens to the restricted full run.');
check(!str_contains($result['stdout'], 'billing passes'), 'The restricted full run stays inside tests/Booking.');

[$root] = repository(true);
put($root, 'bootstrap.php', "<?php\n\n// project bootstrap\n");
put($root, 'custom/selection.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

return SelectionConfig::create()->tests('tests');
PHP);
put($root, 'custom/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create();
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'cli definition inputs']);

$result = cli($root, ['plan', '--tests=tests', '--bootstrap=bootstrap.php', '--changed']);
checkContains('No tests selected (no_workspace_changes)', $result['stdout'], 'A clean workspace with a bootstrap selects nothing.');

put($root, 'bootstrap.php', "<?php\n\n// project bootstrap changed\n");
$result = cli($root, ['plan', '--tests=tests', '--bootstrap=bootstrap.php', '--changed']);
checkContains('invalidated by bootstrap.php', $result['stderr'], 'A changed bootstrap invalidates the selection.');

git($root, ['reset', '--hard']);
put($root, 'custom/resources.php', "<?php\n\ndeclare(strict_types=1);\n\nuse Kaly\\Tests\\Resource\\ResourceDefinitions;\n\nreturn ResourceDefinitions::create();\n// changed\n");
$result = cli($root, ['plan', '--tests=tests', '--resources=custom/resources.php', '--changed']);
checkContains('invalidated by custom/resources.php', $result['stderr'], 'A changed explicit resources file invalidates the selection.');

git($root, ['reset', '--hard']);
put($root, 'custom/selection.php', "<?php\n\ndeclare(strict_types=1);\n\nuse Kaly\\Tests\\Selection\\SelectionConfig;\n\nreturn SelectionConfig::create()->tests('tests');\n// changed\n");
$result = cli($root, ['plan', '--tests=tests', '--selection=custom/selection.php', '--changed']);
checkContains('invalidated by custom/selection.php', $result['stderr'], 'A changed explicit selection file invalidates the selection.');

[$root] = repository(true);
put($root, 'bootstrap.php', "<?php\n\nrequire_once __DIR__ . '/src/Booking/CompositionHelper.php';\n");
put($root, 'src/Booking/CompositionHelper.php', "<?php\n\n// composition helper\n");
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'composition include']);

$result = cli($root, ['plan', '--tests=tests', '--bootstrap=bootstrap.php', '--changed']);
checkContains('No tests selected (no_workspace_changes)', $result['stdout'], 'An unchanged transitive composition include selects nothing.');

put($root, 'src/Booking/CompositionHelper.php', "<?php\n\n// composition helper changed\n");
$result = cli($root, ['plan', '--tests=tests', '--bootstrap=bootstrap.php', '--changed']);
checkContains('Full run: yes', $result['stderr'], 'A transitive composition include widens beyond its narrow module impact.');
checkContains('invalidated by src/Booking/CompositionHelper.php', $result['stderr'], 'A transitive bootstrap include invalidates the selection.');

[$root] = repository(true);
put($root, 'bootstrap.php', "<?php\n\ndefine('KALY_BOOTSTRAP_SEEN', true);\n");
put($root, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

if (!defined('KALY_BOOTSTRAP_SEEN')) {
    throw new RuntimeException('bootstrap was not loaded first');
}

return ResourceDefinitions::create();
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'bootstrap ordering']);

$result = cli($root, ['plan', '--tests=tests', '--bootstrap=bootstrap.php']);
checkSame(0, $result['exit'], 'The bootstrap is loaded before the resource definitions.');

$result = cli($root, ['plan', '--tests=tests']);
checkSame(2, $result['exit'], 'Resource definitions run without the missing bootstrap.');
checkContains('bootstrap was not loaded first', $result['stderr'], 'The bootstrap ordering failure is reported.');

[$root] = repository(true);
put($root, 'other/stray.test.php', "<?php\n");
$result = cli($root, ['plan', '--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'A stray test file does not break the plan.');
checkContains('outside the configured test directories', $result['stderr'], 'The stray test file is warned about.');
checkContains('No tests selected (no_relevant_changes)', $result['stdout'], 'The stray test file is not loaded.');

[$root] = repository(true);
put($root, 'src/Booking/PriceTest.php', <<<'PHP'
<?php

declare(strict_types=1);

final class PriceTest
{
}
PHP);
$result = cli($root, ['plan', '--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'An ordinary source class ending in Test.php does not break the plan.');
checkContains('tests/Booking/Service.test.php', $result['stdout'], 'The ordinary Test.php source class selects its module tests through the CLI.');
check(!str_contains($result['stdout'], 'no_relevant_changes'), 'The ordinary Test.php source class cannot produce a false no_relevant_changes verdict.');

[$root] = repository(true);
put($root, 'tests/selection.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

return SelectionConfig::create()->tests('tests', 'modules/Pay/tests');
PHP);
put($root, 'modules/Pay/tests/Pay/Two.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('pay passes', function (): void {
        expect(1)->toBe(1);
    }),
];
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'second test directory']);
$result = cli($root, []);
checkSame(0, $result['exit'], 'A full run reads every configured test directory.');
checkContains('modules/Pay/tests/Pay/Two.test.php', $result['stdout'], 'The configured second directory is executed.');

$result = cli($root, ['--tests=tests']);
checkSame(0, $result['exit'], 'An explicit --tests run still works.');
check(!str_contains($result['stdout'], 'modules/Pay/tests/Pay/Two.test.php'), 'An explicit --tests overrides the configured directories.');

[$root] = repository(true);
put($root, 'tests/Booking/ArrayObject.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('needs array object', function (\ArrayObject $value): void {
        expect($value['ok'])->toBeTrue();
    }),
];
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'planning failure']);
$result = cli($root, ['--tests=tests']);
checkSame(1, $result['exit'], 'A planning error fails the full run.');
$planningId = 'tests/Booking/ArrayObject.test.php::needs array object';

$errorPlanPath = sys_get_temp_dir() . '/kaly-plan-error-' . bin2hex(random_bytes(5)) . '.json';
$result = cli($root, ['plan', '--tests=tests', '--json=' . $errorPlanPath]);
checkSame(1, $result['exit'], 'A plan with a planning error exits with 1.');
$document = json_decode((string) file_get_contents($errorPlanPath), true);
checkSame('plan', $document['kind'] ?? null, 'A planning error still writes a plan document.');
checkSame(1, $document['totals']['planningErrors'] ?? null, 'The plan counts the planning error.');
checkSame($planningId, $document['planningErrors'][0]['id'] ?? null, 'The plan exposes the planning error id.');
unlink($errorPlanPath);

put($root, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create()
    ->factory(\ArrayObject::class, static fn (): \ArrayObject => new \ArrayObject(['ok' => true]));
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'register array object']);
$result = cli($root, ['--tests=tests']);
checkSame(0, $result['exit'], 'A resolved planning error runs and passes.');

[$root] = repository(true);
put($root, 'tests/Booking/Duplicate.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('price', function (int $value): void {
        expect($value)->toBe(2);
    })->withNamed('vat', ['value' => 1]),
    test('price::vat', function (): void {
        expect(1)->toBe(1);
    }),
];
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'duplicate case ids']);
$result = cli($root, ['--tests=tests']);
checkSame(1, $result['exit'], 'A duplicate final case id fails the run.');
checkContains('declared more than once', $result['stdout'], 'The duplicate id is reported.');
[$root] = repository(true);
put($root, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;

final class FailingWorker
{
    public function release(): void
    {
        throw new RuntimeException('worker release boom');
    }
}

return ResourceDefinitions::create()
    ->factory(
        FailingWorker::class,
        static fn (): FailingWorker => new FailingWorker(),
        static fn (FailingWorker $worker) => $worker->release(),
        Scope::Worker,
    );
PHP);
put($root, 'tests/Booking/Worker.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('worker cleanup fails', function (FailingWorker $worker): void {
        expect($worker instanceof FailingWorker)->toBe(true);
    }),
];
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'failing worker']);

$result = cli($root, ['--tests=tests']);
checkSame(1, $result['exit'], 'A worker cleanup failure fails the run.');
checkContains('Worker cleanup failed', $result['stdout'], 'The worker cleanup failure is reported.');

[$root] = repository(true);
$reportPath = sys_get_temp_dir() . '/kaly-selection-report-' . bin2hex(random_bytes(5)) . '.json';

$result = cli($root, ['plan', '--tests=tests', '--changed', '--json=' . $reportPath]);
checkSame(0, $result['exit'], 'An empty --changed plan exits successfully.');
$emptyPlan = (string) file_get_contents($reportPath);
$document = json_decode($emptyPlan, true);
checkSame('plan', $document['kind'] ?? null, 'An empty plan is a plan document, not an execution report.');
checkSame(0, $document['totals']['definitions'] ?? null, 'An empty plan has no definition.');
checkSame([], $document['tests'] ?? null, 'An empty plan lists no test.');
checkContains('"resourceScopes": {}', $emptyPlan, 'An empty plan writes an empty resource scope table.');
checkSame(false, $document['selection']['fullRun'] ?? null, 'An empty changed plan is not a full run.');
checkSame('no_workspace_changes', $document['emptyReason'] ?? null, 'An empty changed plan reports no_workspace_changes.');
checkSame('changed', $document['scope']['selection'] ?? null, 'The empty report exposes the changed scope.');
checkSame(false, $document['scope']['inventoryRestricted'] ?? null, 'The empty report exposes an unrestricted inventory.');
checkSame(false, $document['scope']['filtered'] ?? null, 'The empty report exposes no filters.');

$planPath = sys_get_temp_dir() . '/kaly-plan-' . bin2hex(random_bytes(5)) . '.json';
$result = cli($root, ['plan', '--tests=tests', '--json=' . $planPath]);
checkSame(0, $result['exit'], 'A full plan writes a plan document.');
$plan = json_decode((string) file_get_contents($planPath), true);
checkSame('plan', $plan['kind'] ?? null, 'A plan document is distinct from a run report.');
checkSame(1, $plan['schemaVersion'] ?? null, 'The plan document carries the schema version.');
checkSame(2, $plan['totals']['definitions'] ?? null, 'The plan counts the discovered definitions.');
checkSame(2, $plan['totals']['cases'] ?? null, 'The plan counts the planned cases.');
checkSame(0, $plan['totals']['planningErrors'] ?? null, 'A clean plan has no planning error.');
checkSame(null, $plan['emptyReason'] ?? null, 'A non-empty plan has no empty reason.');
checkSame(null, $plan['selection'] ?? null, 'A full plan has no changed selection.');
checkSame('full', $plan['scope']['selection'] ?? null, 'The plan exposes the full scope.');
checkSame(2, count($plan['tests'] ?? []), 'The plan lists every planned test.');
$plannedFiles = array_column($plan['tests'] ?? [], 'file');
check(in_array('tests/Booking/Service.test.php', $plannedFiles, true), 'The plan lists the Booking test.');
check(in_array('tests/Billing/Invoice.test.php', $plannedFiles, true), 'The plan lists the Billing test.');
check(isset($plan['phases']['selectionMs'], $plan['phases']['discoveryMs'], $plan['phases']['planningMs']), 'The plan exposes its phases.');

$result = cli($root, ['plan', '--tests=tests', '--requires=missing', '--json=' . $planPath]);
checkSame(0, $result['exit'], 'A filtered empty plan exits successfully.');
$plan = json_decode((string) file_get_contents($planPath), true);
checkSame('plan', $plan['kind'] ?? null, 'A filtered plan is still a plan document.');
checkSame([], $plan['tests'] ?? null, 'A filtered plan lists no test.');
checkSame('excluded_by_filters', $plan['emptyReason'] ?? null, 'A filtered plan reports the exclusion.');

$result = cli($root, ['plan', '--filter=booking', '--requires=missing', '--json=' . $planPath]);
checkSame(0, $result['exit'], 'A standalone --filter composes with resource constraints.');
$plan = json_decode((string) file_get_contents($planPath), true);
checkSame('excluded_by_filters', $plan['emptyReason'] ?? null, 'A resource-constrained filter reports an explicit empty exclusion.');
$result = cli($root, ['plan', '--filter=absent']);
checkSame(2, $result['exit'], 'An unmatched --filter remains an invocation error.');
checkContains('--filter did not match any test case.', $result['stderr'], 'The unmatched-filter error is explicit.');

// One CLI scenario locks the plan document contract: datasets, tags, skips,
// transitive resources and the guarantee that planning acquires nothing.
$planRoot = sys_get_temp_dir() . '/kaly-plan-shape-' . bin2hex(random_bytes(5));
mkdir($planRoot, 0o777, true);
SmokeState::$fixtures[] = $planRoot;

put($planRoot, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;

final class PlanStorage {}

final class PlanMarker
{
    public function __construct(public readonly PlanStorage $storage) {}
}

final class PlanWorkerClock {}

return ResourceDefinitions::create()
    ->factory(PlanStorage::class, static fn (): PlanStorage => new PlanStorage())
    ->factory(
        PlanMarker::class,
        static function (PlanStorage $storage): PlanMarker {
            // A plan must never reach this factory.
            file_put_contents(dirname(__DIR__) . '/plan-acquired.txt', 'acquired');

            return new PlanMarker($storage);
        },
    )
    ->tag(PlanMarker::class, 'storage')
    ->factory(
        PlanWorkerClock::class,
        static fn (): PlanWorkerClock => new PlanWorkerClock(),
        scope: Scope::Worker,
    );
PHP);

put($planRoot, 'tests/Plan/Marker.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('marks a set of invitations', function (PlanMarker $marker, PlanWorkerClock $clock, string $email): void {
        expect($marker->storage instanceof PlanStorage)->toBeTrue();
        expect($clock instanceof PlanWorkerClock)->toBeTrue();
        expect(str_contains($email, '@'))->toBeTrue();
    })->with(['email' => 'ada@example.com'], ['email' => 'grace@example.com']),

    test('needs an external service', function (): void {
        expect(true)->toBeTrue();
    })->skip('Requires an external service.'),
];
PHP);

$targetedInventory = cli($planRoot, ['plan', 'tests/Plan/Marker.test.php', '--tests=tests']);
checkSame(0, $targetedInventory['exit'], 'An exact target composes with its explicit inventory.');
$excludedExactTarget = cli($planRoot, [
    'tests/Plan/Marker.test.php:8',
    '--without=storage',
]);
checkSame(2, $excludedExactTarget['exit'], 'A resource-constrained exact target cannot become an empty success.');
checkContains('not executable in the selected resource composition', $excludedExactTarget['stderr'], 'The excluded exact-target diagnostic is explicit.');

$shapePath = sys_get_temp_dir() . '/kaly-plan-shape-' . bin2hex(random_bytes(5)) . '.json';
$shapeJunit = $planRoot . '/plan.xml';
$rejectedJunit = cli($planRoot, ['plan', '--tests=tests', '--json=' . $shapePath, '--junit=' . $shapeJunit]);
checkSame(2, $rejectedJunit['exit'], 'A plan rejects a JUnit execution report.');
checkContains('execution-only options', $rejectedJunit['stderr'], 'The plan/JUnit diagnostic is explicit.');
check(!is_file($shapeJunit), 'A rejected plan does not write a JUnit report.');
$rejectedEvents = cli($planRoot, ['plan', '--tests=tests', '--events=' . $planRoot . '/events.ndjson']);
checkSame(2, $rejectedEvents['exit'], 'A plan rejects execution events.');
$rejectedWorkers = cli($planRoot, ['plan', '--tests=tests', '--workers=2']);
checkSame(2, $rejectedWorkers['exit'], 'A plan rejects worker execution configuration.');
$rejectedSlowest = cli($planRoot, ['plan', '--tests=tests', '--slowest=1']);
checkSame(2, $rejectedSlowest['exit'], 'A plan rejects slow-case execution configuration.');
$rejectedSlowestMs = cli($planRoot, ['plan', '--tests=tests', '--slowest-ms=0']);
checkSame(2, $rejectedSlowestMs['exit'], 'A plan rejects slow-case threshold configuration.');
$rejectedInternalWorker = cli($planRoot, ['plan', '--worker=' . $planRoot . '/worker-job']);
checkSame(2, $rejectedInternalWorker['exit'], 'A plan cannot dispatch an internal worker.');
checkContains('--worker', $rejectedInternalWorker['stderr'], 'The plan/internal-worker diagnostic is explicit.');
$result = cli($planRoot, ['plan', '--tests=tests', '--json=' . $shapePath]);
checkSame(0, $result['exit'], 'A plan with a dataset, a tagged resource and a skipped definition exits successfully.');
check(!is_file($planRoot . '/plan-acquired.txt'), 'A plan does not acquire resources: the factory marker is absent.');

$shapeRaw = (string) file_get_contents($shapePath);
$shape = json_decode($shapeRaw, true);
checkSame('plan', $shape['kind'] ?? null, 'The shape scenario writes a plan document.');
checkSame(2, $shape['totals']['definitions'] ?? null, 'The plan counts the dataset and skipped definitions.');
checkSame(3, $shape['totals']['cases'] ?? null, 'The plan counts the dataset cases and the skipped case.');

$byId = [];

foreach ($shape['tests'] ?? [] as $entry) {
    $byId[$entry['id']] = $entry;
}

$datasetId = 'tests/Plan/Marker.test.php::marks a set of invitations';
$skippedId = 'tests/Plan/Marker.test.php::needs an external service';
check(isset($byId[$datasetId], $byId[$skippedId]), 'The plan lists the dataset and skipped definitions.');

checkSame(
    [$datasetId . '::#1', $datasetId . '::#2'],
    $byId[$datasetId]['caseIds'] ?? null,
    'Unnamed dataset cases keep stable positional ids.',
);
checkSame(2, $byId[$datasetId]['cases'] ?? null, 'The plan counts the dataset cases.');
checkSame(
    ['PlanStorage', 'PlanMarker', 'PlanWorkerClock'],
    $byId[$datasetId]['resources'] ?? null,
    'The plan lists the transitive resources of a case.',
);
checkSame(['storage'], $byId[$datasetId]['tags'] ?? null, 'The plan lists the tags of a planned case.');
checkSame(null, $byId[$datasetId]['skip'], 'A planned definition has no skip reason.');
checkSame('Requires an external service.', $byId[$skippedId]['skip'], 'A skipped definition keeps its reason.');

$resourceScopes = $shape['resourceScopes'] ?? [];
ksort($resourceScopes);
checkSame(
    ['PlanMarker' => 'test', 'PlanStorage' => 'test', 'PlanWorkerClock' => 'worker'],
    $resourceScopes,
    'The plan exposes the lifetime of every registered resource, transitive dependencies included.',
);
unlink($shapePath);

[$fallbackRoot] = repository(true);
put($fallbackRoot, 'composer.lock', "{\"changed\": true}\n");
$result = cli($fallbackRoot, ['plan', '--tests=tests', '--changed', '--json=' . $planPath]);
checkSame(0, $result['exit'], 'A full fallback plan exits successfully.');
$plan = json_decode((string) file_get_contents($planPath), true);
checkSame(true, $plan['selection']['fullRun'] ?? null, 'A full fallback plan exposes the widened selection.');
checkContains('invalidated by composer.lock', implode("\n", $plan['selection']['fullReasons'] ?? []), 'The plan exposes why the selection widened.');
checkSame('changed', $plan['scope']['selection'] ?? null, 'A full fallback plan keeps the changed scope.');
checkSame(2, $plan['totals']['definitions'] ?? null, 'A full fallback plan lists the whole inventory.');
unlink($planPath);

put($root, 'README.md', "# Changed\n");
$result = cli($root, ['--tests=tests', '--changed', '--json=' . $reportPath]);
checkSame(0, $result['exit'], 'A documentation-only change exits successfully.');
$document = json_decode((string) file_get_contents($reportPath), true);
checkSame('run', $document['kind'] ?? null, 'An execution report is a run document.');
checkSame('no_relevant_changes', $document['emptyReason'] ?? null, 'A documentation-only change reports no_relevant_changes.');

$result = cli($root, ['--tests=tests/Booking', '--json=' . $reportPath]);
checkSame(0, $result['exit'], 'A restricted run writes a report.');
$document = json_decode((string) file_get_contents($reportPath), true);
checkSame('run', $document['kind'] ?? null, 'An execution report is a run document.');
checkSame(true, $document['scope']['inventoryRestricted'] ?? null, 'The report exposes a restricted inventory.');
checkSame(null, $document['emptyReason'] ?? null, 'A non-empty run has no empty reason.');

$result = cli($root, ['--tests=tests', '--requires=missing', '--json=' . $reportPath]);
checkSame(0, $result['exit'], 'A filtered empty run exits successfully.');
$document = json_decode((string) file_get_contents($reportPath), true);
checkSame('excluded_by_filters', $document['emptyReason'] ?? null, 'A filter exclusion is reported.');
checkSame(true, $document['scope']['filtered'] ?? null, 'The report exposes active filters.');
unlink($reportPath);

$noGit = sys_get_temp_dir() . '/kaly-selection-nogit-' . bin2hex(random_bytes(5));
mkdir($noGit, 0o777, true);
SmokeState::$fixtures[] = $noGit;
put($noGit, 'tests/selection.php', '<?php return \Kaly\Tests\Selection\SelectionConfig::create();');
put($noGit, 'tests/Example.test.php', "<?php\n");
$result = cli($noGit, ['plan', '--tests=tests', '--changed']);
checkSame(2, $result['exit'], '--changed outside a Git repository fails explicitly.');
checkContains('Git', $result['stderr'], 'The Git failure is reported.');

// ---------------------------------------------------------------------------
// Exact-file selection maps
// ---------------------------------------------------------------------------

[$root] = repository();
$exact = SelectionConfig::create()
    ->tests('tests')
    ->map('src/BookingService.php', 'tests/Booking/Service.test.php')
    ->map('src/Shared/Util.php', 'tests/Booking/Service.test.php')
    ->map('src/Shared/Util.php', 'tests/Billing/Invoice.test.php');
put($root, 'src/BookingService.php', "<?php\n");
$selection = select($root, $exact);
checkSame(false, $selection->fullRun, 'An exact source file maps without a full run.');
checkSame(['tests/Booking/Service.test.php'], $selection->files, 'An exact source file selects an exact target file.');

[$root] = repository();
$exact = SelectionConfig::create()
    ->tests('tests')
    ->map('src/BookingService.php', 'tests/Booking/Service.test.php');
put($root, 'src/BookingService2.php', "<?php\n");
$selection = select($root, $exact);
checkSame(true, $selection->fullRun, 'An exact map does not match a longer sibling name.');

[$root] = repository();
$prefixed = SelectionConfig::create()
    ->tests('tests')
    ->map('resources', 'tests/Shared/Util.test.php');
put($root, 'resources/layout.php', "<?php\n");
$selection = select($root, $prefixed);
checkSame(false, $selection->fullRun, 'A directory map still maps without a full run.');
checkSame(['tests/Shared/Util.test.php'], $selection->files, 'A directory map selects an exact target file.');

// ---------------------------------------------------------------------------
// Nested configuration diagnostic
// ---------------------------------------------------------------------------

[$root] = repository();
put($root, 'tests/Pilot/Store.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('needs an unregistered resource', function (\App\Missing\Store $store): void {
        expect($store)->toBeInstanceOf(\App\Missing\Store::class);
    }),
];
PHP);
put($root, 'tests/Pilot/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create();
PHP);
$result = cli($root, ['--tests=tests/Pilot']);
checkSame(1, $result['exit'], 'An unregistered resource fails the plan.');
checkContains(
    'pass --resources=tests/Pilot/resources.php',
    $result['stdout'] . $result['stderr'],
    'A nested resources file is pointed at explicitly.',
);

[$root] = repository(true);
put($root, 'tests/Exit.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('fails before exit', function (): void {
        expect(1)->toBe(2);
    }),
    test('exits successfully', function (): void {
        exit(0);
    }),
];
PHP);
$result = cli($root, ['--tests=tests']);
check($result['exit'] !== 0, 'A successful exit inside a test cannot mask a failed run.');
checkContains('exited before completion', $result['stderr'], 'The incomplete sequential run is explicit.');

completeContractHarness('selection');
