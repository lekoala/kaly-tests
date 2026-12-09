<?php

declare(strict_types=1);

namespace Kaly\Tests\Contracts\Selection;

use RuntimeException;
use Kaly\Tests\Selection\ChangedSelector;
use Kaly\Tests\Selection\FailedHistory;
use Kaly\Tests\Selection\GitChanges;
use Kaly\Tests\Selection\RunOutcome;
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

function select(string $root, SelectionConfig $config, ?string $ref = null, array $previous = []): Selection
{
    return (new ChangedSelector($config))->select((new GitChanges())->read($root, $ref), $previous, $root);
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

function failingRepository(): string
{
    [$root] = repository(true);
    put($root, 'tests/Booking/Failing.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('booking fails', function (): void {
        expect(1)->toBe(2);
    }),
];
PHP);
    git($root, ['add', '-A']);
    git($root, ['commit', '-m', 'failing test']);

    $result = cli($root, ['--tests=tests']);
    checkSame(1, $result['exit'], 'The fixture full run fails.');
    check(is_file($root . '/.kaly-tests/failed.json'), 'The fixture writes the failure history.');

    return $root;
}

/** @return list<string> */
function failedIds(string $root): array
{
    $document = json_decode((string) file_get_contents($root . '/.kaly-tests/failed.json'), true);

    return is_array($document) && is_array($document['failed'] ?? null) ? $document['failed'] : [];
}

/** @return list<string> */
function planningIds(string $root): array
{
    $document = json_decode((string) file_get_contents($root . '/.kaly-tests/failed.json'), true);

    return is_array($document) && is_array($document['planning'] ?? null) ? $document['planning'] : [];
}

/** @return array{runId: string, reasons: list<string>, at: string}|null */
function historyMarker(string $root): ?array
{
    $path = $root . '/.kaly-tests/failed.json';

    if (!is_file($path)) {
        return null;
    }

    $document = json_decode((string) file_get_contents($path), true);
    $marker = is_array($document) ? ($document['marker'] ?? null) : null;

    return is_array($marker) ? $marker : null;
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

[$root] = repository();
$config = SelectionConfig::create()
    ->tests('tests')
    ->moduleRoot('modules')
    ->module('Booking', 'Shared')
    ->module('Billing', 'Shared');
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
checkSame(['tests/View/List.test.php'], $selection->files, 'An explicit map is matched against the configurable module root.');
git($root, ['add', 'modules/Booking/Page.php']);
git($root, ['commit', '-m', 'add module file']);
git($root, ['mv', 'modules/Booking/Page.php', 'modules/Booking/Renamed.php']);
$selection = select($root, $config);
check($selection->fullRun, 'A rename inside the configurable module root falls back to a full run.');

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
$result = cli($workspaceInventoryRoot, ['--tests=.', '--no-failed-history']);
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
$selection = select($root, $config);

if (PHP_OS_FAMILY === 'Windows') {
    checkContains('tests/Booking/Service.test.php', implode(',', $selection->files), 'Module dependency matching is case-insensitive on Windows.');
} else {
    check(!in_array('tests/Booking/Service.test.php', $selection->files, true), 'Module dependency matching stays case-sensitive outside Windows.');
}

[$root] = repository();
$config = SelectionConfig::create()->tests('tests')->map('src/Booking', 'tests/Custom')->module('booking', 'Shared');
put($root, 'tests/Custom/Consumer.test.php', "<?php\n");
git($root, ['add', 'tests/Custom/Consumer.test.php']);
git($root, ['commit', '-m', 'add custom consumer test']);
put($root, 'src/Shared/Util.php', "<?php // mapped case probe\n");
$selection = select($root, $config);

if (PHP_OS_FAMILY === 'Windows') {
    checkContains('tests/Custom/Consumer.test.php', implode(',', $selection->files), 'A differently cased consumer uses its explicit map on Windows.');
} else {
    check(!in_array('tests/Custom/Consumer.test.php', $selection->files, true), 'A differently cased consumer does not use a case-mismatched map outside Windows.');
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
check($selection->fullRun, 'A deleted mapped Markdown asset forces a full run.');
checkContains('source deletion or rename', implode(' ', $selection->fullReasons), 'The mapped Markdown deletion reason is explicit.');

git($root, ['reset', '--hard']);
mkdir($root . '/docs');
git($root, ['mv', 'resources/views/mail/welcome.md', 'docs/welcome.md']);
$selection = select($root, $config);
check($selection->fullRun, 'A mapped Markdown asset renamed into an ignored path forces a full run.');

git($root, ['reset', '--hard']);
git($root, ['mv', 'resources/views/mail/welcome.md', 'resources/views/mail/hello.md']);
$selection = select($root, $config);
check($selection->fullRun, 'A renamed mapped Markdown asset forces a full run.');

git($root, ['reset', '--hard']);
git($root, ['rm', 'README.md']);
$selection = select($root, $config);
check($selection->isEmpty(), 'A deleted unmapped document selects nothing.');
check(!$selection->fullRun, 'A deleted unmapped document remains inert.');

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
$moduleMapSource = PHP_OS_FAMILY === 'Windows' ? 'src/BOOKING' : 'src/Booking';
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
mkdir($root . '/docs');
git($root, ['mv', 'tests/support.php', 'docs/support.php']);
$selection = select($root, $config);
check($selection->fullRun, 'A support file renamed out of the test directory forces a full run.');
checkContains('test support file changed', implode(' ', $selection->fullReasons), 'The moved support file is reported.');

[$root, $config] = repository(true);
unlink($root . '/.gitignore');
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'drop gitignore']);
put($root, '.kaly-tests/failed.json', "{\"version\":1,\"failed\":[]}\n");
$selection = select($root, $config);
check($selection->isEmpty(), 'An untracked history file selects no tests.');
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
check($selection->fullRun, 'A deleted source file forces a full run.');
checkContains('source deletion or rename', implode(' ', $selection->fullReasons), 'The deletion reason is explicit.');

[$root, $config] = repository();
git($root, ['mv', 'src/Booking/Service.php', 'src/Billing/Service.php']);
$selection = select($root, $config);
check($selection->fullRun, 'A renamed source file forces a full run.');

[$root, $config] = repository();
git($root, ['mv', 'src/Booking/Service.php', 'tests/Booking/FromSource.test.php']);
$selection = select($root, $config);
check($selection->fullRun, 'A source file renamed to a test file still forces a full run.');
checkContains('source deletion or rename', implode(' ', $selection->fullReasons), 'The source removal is explicit for a rename to a test file.');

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
check($selection->fullRun, 'A source rename out of the project forces a full run.');
checkContains('source deletion or rename', implode(' ', $selection->fullReasons), 'The outgoing source rename is reported as a deletion.');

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
check($selection->fullRun, 'A source rename inside the project still forces a full run.');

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

[$root, $config] = repository();
$selection = select($root, $config, null, ['tests/Booking/Service.test.php::booking passes']);
checkSame(['tests/Booking/Service.test.php'], $selection->files, 'A previous failure is reintegrated.');
checkContains('previous failure', implode(' ', $selection->reasons['tests/Booking/Service.test.php']), 'The previous-failure reason is explicit.');

[$root, $config] = repository();
$selection = (new ChangedSelector($config, ['./tests/Booking/']))->select([], [
    'tests/Booking/Service.test.php::booking passes',
    'tests/Billing/Invoice.test.php::billing passes',
], $root);
checkSame(['tests/Booking/Service.test.php'], $selection->files, 'A previous failure outside the inventory restriction is not reintegrated.');

[$root, $config] = repository();
$selection = select($root, $config, null, ['tests/Gone/Gone.test.php::gone']);
check($selection->isEmpty(), 'A missing previous failure is not selected.');
checkContains('no longer exists', implode(' ', $selection->warnings), 'A missing previous failure is reported.');

// ---------------------------------------------------------------------------
// CLI integration
// ---------------------------------------------------------------------------

[$root, $config] = repository(true);
put($root, 'src/Booking/Service.php', "<?php // changed\n");
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(0, $result['exit'], 'CLI --changed --plan exits successfully.');
checkContains('Changed:', $result['stderr'], 'CLI --changed prints changed files on stderr.');
checkContains('tests/Booking/Service.test.php', $result['stdout'], 'CLI --changed prints selected files.');
checkContains('booking passes', $result['stdout'], 'CLI --changed plans the selected definition.');

$result = cli($root, ['--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'CLI --changed runs the selected tests.');
checkContains('PASSED', $result['stdout'], 'CLI --changed reports the execution.');

git($root, ['reset', '--hard']);
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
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
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(0, $result['exit'], 'An invalidated documentation path plans successfully.');
checkContains('Full run: yes', $result['stderr'], 'An invalidated documentation path forces a full run.');
check(!str_contains($result['stdout'], 'No tests selected'), 'The invalidated run is not an empty selection.');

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
$result = cli($root, ['--changed', '--plan']);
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
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
check(!str_contains($result['stdout'], 'extra booking passes'), '--tests restricts the changed inventory.');
checkContains('outside the configured test directories', $result['stderr'], 'The excluded test file is reported.');
git($root, ['reset', '--hard']);

[$root] = repository(true);
put($root, 'src/Booking/Service.php', "<?php // changed\n");
$result = cli($root, ['--tests=tests/Booking', '--changed', '--plan']);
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
$result = cli($root, ['--tests=tests/Booking', '--changed', '--plan']);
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

$result = cli($root, ['--tests=tests', '--bootstrap=bootstrap.php', '--changed', '--plan']);
checkContains('No tests selected (no_workspace_changes)', $result['stdout'], 'A clean workspace with a bootstrap selects nothing.');

put($root, 'bootstrap.php', "<?php\n\n// project bootstrap changed\n");
$result = cli($root, ['--tests=tests', '--bootstrap=bootstrap.php', '--changed', '--plan']);
checkContains('invalidated by bootstrap.php', $result['stderr'], 'A changed bootstrap invalidates the selection.');

git($root, ['reset', '--hard']);
put($root, 'custom/resources.php', "<?php\n\ndeclare(strict_types=1);\n\nuse Kaly\\Tests\\Resource\\ResourceDefinitions;\n\nreturn ResourceDefinitions::create();\n// changed\n");
$result = cli($root, ['--tests=tests', '--resources=custom/resources.php', '--changed', '--plan']);
checkContains('invalidated by custom/resources.php', $result['stderr'], 'A changed explicit resources file invalidates the selection.');

git($root, ['reset', '--hard']);
put($root, 'custom/selection.php', "<?php\n\ndeclare(strict_types=1);\n\nuse Kaly\\Tests\\Selection\\SelectionConfig;\n\nreturn SelectionConfig::create()->tests('tests');\n// changed\n");
$result = cli($root, ['--tests=tests', '--selection=custom/selection.php', '--changed', '--plan']);
checkContains('invalidated by custom/selection.php', $result['stderr'], 'A changed explicit selection file invalidates the selection.');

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

$result = cli($root, ['--tests=tests', '--bootstrap=bootstrap.php', '--plan']);
checkSame(0, $result['exit'], 'The bootstrap is loaded before the resource definitions.');

$result = cli($root, ['--tests=tests', '--plan']);
checkSame(2, $result['exit'], 'Resource definitions run without the missing bootstrap.');
checkContains('bootstrap was not loaded first', $result['stderr'], 'The bootstrap ordering failure is reported.');

[$root] = repository(true);
put($root, 'other/stray.test.php', "<?php\n");
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(0, $result['exit'], 'A stray test file does not break the plan.');
checkContains('outside the configured test directories', $result['stderr'], 'The stray test file is warned about.');
checkContains('No tests selected (no_relevant_changes)', $result['stdout'], 'The stray test file is not loaded.');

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

$payTest = $root . '/modules/Pay/tests/Pay/Two.test.php';
$passingPayTest = (string) file_get_contents($payTest);
put($root, 'modules/Pay/tests/Pay/Two.test.php', str_replace('expect(1)->toBe(1);', 'expect(1)->toBe(2);', $passingPayTest));
$result = cli($root, []);
checkSame(1, $result['exit'], 'A full run records a failure outside a later --tests restriction.');
checkContains('modules/Pay/tests/Pay/Two.test.php::pay passes', implode(',', failedIds($root)), 'The outside failure is recorded.');
git($root, ['checkout', '--', 'modules/Pay/tests/Pay/Two.test.php']);
put($root, 'README.md', "# Changed outside tests\n");
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(0, $result['exit'], 'A restricted changed plan ignores an outside previous failure.');
check(!str_contains($result['stdout'], 'modules/Pay/tests/Pay/Two.test.php'), 'The outside previous failure is not reintegrated.');
checkContains('No tests selected (no_relevant_changes)', $result['stdout'], 'The restricted selection stays empty.');
checkContains('modules/Pay/tests/Pay/Two.test.php::pay passes', implode(',', failedIds($root)), 'The outside failure remains in history.');

[$root, $config] = repository(true);
put($root, 'tests/Booking/Failing.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('booking fails', function (): void {
        expect(1)->toBe(2);
    }),
];
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'failing test']);
$result = cli($root, ['--tests=tests']);
checkSame(1, $result['exit'], 'A full run records the failing test.');
check(is_file($root . '/.kaly-tests/failed.json'), 'The failure history is written.');

put($root, 'README.md', "# Changed\n");
$result = cli($root, ['--tests=./tests', '--changed', '--plan']);
checkSame(0, $result['exit'], '--changed --plan exits successfully with a previous failure.');
checkContains('tests/Booking/Failing.test.php', $result['stdout'], 'A previous failure is reintegrated by --changed.');
checkContains('previous failure', $result['stderr'], 'The previous failure is justified.');

$result = cli($root, ['--tests=tests', '--changed', '--plan', '--no-failed-history']);
checkContains('No tests selected (no_relevant_changes)', $result['stdout'], '--no-failed-history ignores previous failures.');

put($root, 'tests/Booking/Failing.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('booking fails', function (): void {
        expect(1)->toBe(1);
    }),
];
PHP);
$result = cli($root, ['--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'The corrected previous failure passes.');
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'fix failing test']);
put($root, 'README.md', "# Changed again\n");
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkContains('No tests selected (no_relevant_changes)', $result['stdout'], 'A resolved previous failure is removed from the history.');

$root = failingRepository();
$failedId = 'tests/Booking/Failing.test.php::booking fails';
checkContains($failedId, implode(',', failedIds($root)), 'The failure is recorded before deletion.');
$historyBefore = (string) file_get_contents($root . '/.kaly-tests/failed.json');
$plan = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame($historyBefore, (string) file_get_contents($root . '/.kaly-tests/failed.json'), '--plan does not update the failure history.');

unlink($root . '/tests/Booking/Failing.test.php');
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(0, $result['exit'], 'A deleted test file does not break --changed --plan.');
check(in_array($failedId, failedIds($root), true), '--plan keeps a deleted failure in the history.');
checkContains('no longer exists', $result['stderr'], 'The plan reports the missing previous failure.');

$result = cli($root, ['--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'A real changed run survives a deleted test file.');
check(!in_array($failedId, failedIds($root), true), 'A real run prunes a deleted failure.');
checkContains('removed missing previous failure', $result['stderr'], 'The pruned failure is reported.');

$root = failingRepository();
$failedId = 'tests/Booking/Failing.test.php::booking fails';
git($root, ['mv', 'tests/Booking/Failing.test.php', 'tests/Booking/Renamed.test.php']);
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(0, $result['exit'], 'A renamed test file does not break --changed --plan.');
check(in_array($failedId, failedIds($root), true), '--plan keeps the old id after a rename.');
checkContains('tests/Booking/Renamed.test.php', $result['stdout'], 'The renamed test is selected.');

$result = cli($root, ['--tests=tests', '--changed']);
checkSame(1, $result['exit'], 'A real changed run executes the renamed failing test.');
check(!in_array($failedId, failedIds($root), true), 'The old id is pruned after a real run.');

$root = failingRepository();
$failedId = 'tests/Booking/Failing.test.php::booking fails';
put($root, 'tests/Booking/Failing.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('booking fails', function (): void {
        expect(1)->toBe(2);
    })->skip('later'),
];
PHP);
$result = cli($root, ['--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'A skipped test is not a failure.');
check(in_array($failedId, failedIds($root), true), 'A skipped failure is kept in the history.');

[$root] = repository(true);
put($root, 'tests/FakeDb.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class FakeDb {}\n");
put($root, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

require_once __DIR__ . '/FakeDb.php';

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create()
    ->factory(FakeDb::class, static fn (): FakeDb => new FakeDb())
    ->tag(FakeDb::class, 'database');
PHP);
put($root, 'tests/Booking/DbFailing.test.php', <<<'PHP'
<?php
declare(strict_types=1);

require_once __DIR__ . '/../FakeDb.php';

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('db fails', function (FakeDb $database): void {
        expect(1)->toBe(2);
    }),
];
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'database failure']);
$full = cli($root, ['--tests=tests']);
checkSame(1, $full['exit'], 'The database fixture fails its full run.');
$dbFailedId = 'tests/Booking/DbFailing.test.php::db fails';
check(in_array($dbFailedId, failedIds($root), true), 'The database failure is recorded.');
put($root, 'README.md', "# Changed\n");
$result = cli($root, ['--tests=tests', '--changed', '--without=database']);
checkSame(0, $result['exit'], '--without excludes a previously failed database test.');
checkContains('No tests selected (excluded_by_filters)', $result['stdout'], 'The excluded database test leaves no selection.');
check(in_array($dbFailedId, failedIds($root), true), '--without does not clear the failure history.');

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
check(in_array($planningId, planningIds($root), true), 'A planning error is retained in the history.');
check(!in_array($planningId, failedIds($root), true), 'A planning error is kept apart from ordinary failures.');

$errorPlanPath = sys_get_temp_dir() . '/kaly-plan-error-' . bin2hex(random_bytes(5)) . '.json';
$result = cli($root, ['--tests=tests', '--plan', '--json=' . $errorPlanPath]);
checkSame(1, $result['exit'], 'A plan with a planning error exits with 1.');
$document = json_decode((string) file_get_contents($errorPlanPath), true);
checkSame('plan', $document['kind'] ?? null, 'A planning error still writes a plan document.');
checkSame(1, $document['totals']['planningErrors'] ?? null, 'The plan counts the planning error.');
checkSame($planningId, $document['planningErrors'][0]['id'] ?? null, 'The plan exposes the planning error id.');
unlink($errorPlanPath);

$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(1, $result['exit'], 'A clean --changed run reintegrates a planning failure.');
checkContains('ArrayObject.test.php', $result['stdout'], 'The planning failure is selected from history.');
checkContains('not a registered resource', $result['stdout'], 'The planning failure is reported again.');

put($root, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create()
    ->factory(\ArrayObject::class, static fn (): \ArrayObject => new \ArrayObject(['ok' => true]));
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'register array object']);
$result = cli($root, ['--tests=tests', '--changed']);
checkSame(0, $result['exit'], 'A resolved planning failure runs and passes.');
check(!in_array($planningId, planningIds($root), true), 'A resolved planning failure is cleared from the history.');
check(!in_array($planningId, failedIds($root), true), 'A resolved planning failure is not left as an ordinary failure.');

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
$duplicateId = 'tests/Booking/Duplicate.test.php::price::vat';
check(in_array($duplicateId, failedIds($root), true), 'A duplicate id does not erase the failure history.');

$historyRoot = sys_get_temp_dir() . '/kaly-history-smoke-' . bin2hex(random_bytes(5));
mkdir($historyRoot, 0o777, true);
SmokeState::$fixtures[] = $historyRoot;
$historyPath = $historyRoot . '/failed.json';

$first = new FailedHistory($historyPath);
$first->snapshot();
$second = new FailedHistory($historyPath);
$second->snapshot();

$first->update([], false, [], [], new RunOutcome('run-a', ['worker_lifecycle'], false));
$marker = (new FailedHistory($historyPath))->marker();
checkSame('run-a', $marker['runId'] ?? null, 'A lifecycle failure records the incomplete marker.');

$second->update([], false, [], [], new RunOutcome('run-b', [], true));
$marker = (new FailedHistory($historyPath))->marker();
checkSame('run-a', $marker['runId'] ?? null, 'A stale successful run cannot clear a newer marker.');

$third = new FailedHistory($historyPath);
$third->snapshot();
$third->update([], false, [], [], new RunOutcome('run-c', [], true));
checkSame(null, (new FailedHistory($historyPath))->marker(), 'A fresh successful full run clears the marker.');
checkSame([], glob($historyRoot . '/*tmp-*') ?: [], 'No temporary history file is left behind.');

foreach (['restricted', 'filtered'] as $label) {
    $path = $historyRoot . '/' . $label . '.json';
    $seed = new FailedHistory($path);
    $seed->snapshot();
    $seed->update([], false, [], [], new RunOutcome('run-' . $label, ['worker_lifecycle'], false));

    $successful = new FailedHistory($path);
    $successful->snapshot();
    $successful->update([], false, [], [], new RunOutcome('run-' . $label . '-next', [], false));

    $marker = (new FailedHistory($path))->marker();
    checkSame('run-' . $label, $marker['runId'] ?? null, 'A ' . $label . ' successful run cannot clear the marker.');
}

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
$marker = historyMarker($root);
checkSame('worker_lifecycle', $marker['reasons'][0] ?? null, 'A worker cleanup failure marks the run incomplete.');
checkContains('Worker cleanup failed', $result['stdout'], 'The worker cleanup failure is reported.');

$historyBefore = (string) file_get_contents($root . '/.kaly-tests/failed.json');
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(0, $result['exit'], 'An incomplete marker widens --changed --plan.');
checkContains('Full run: yes', $result['stderr'], 'The marker forces a full selection.');
checkContains('previous run was incomplete', $result['stderr'], 'The marker reason is reported.');
checkContains('Worker.test.php', $result['stdout'], 'The full selection includes the unexecuted test.');
checkSame($historyBefore, (string) file_get_contents($root . '/.kaly-tests/failed.json'), '--plan keeps the incomplete marker.');

file_put_contents($root . '/.kaly-tests/failed.json', '{corrupt');
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(0, $result['exit'], 'Corrupt failure history widens --changed --plan rather than selecting nothing.');
checkContains('Full run: yes', $result['stderr'], 'Corrupt failure history forces a full selection.');
checkContains('failure history is unreadable or invalid', $result['stderr'], 'The corrupt-history widening reason is explicit.');
checkContains('Invalid failure history:', $result['stderr'], 'The corrupt-history diagnostic names the store.');
checkContains('Worker.test.php', $result['stdout'], 'Corrupt history cannot hide previously unexecuted tests.');
checkSame('{corrupt', (string) file_get_contents($root . '/.kaly-tests/failed.json'), '--plan does not rewrite corrupt failure history.');

$structurallyCorruptHistory = '{"version":2,"failed":[1],"planning":[]}';
file_put_contents($root . '/.kaly-tests/failed.json', $structurallyCorruptHistory);
$result = cli($root, ['--tests=tests', '--changed', '--plan']);
checkSame(0, $result['exit'], 'Structurally corrupt failure history still widens --changed --plan.');
checkContains('failure history is unreadable or invalid', $result['stderr'], 'Structural history corruption cannot narrow selection silently.');
$result = cli($root, ['tests/Booking/Worker.test.php']);
checkSame(1, $result['exit'], 'A restricted run still reports its own failure with corrupt history.');
checkContains('Invalid failure history:', $result['stderr'], 'The restricted run reports the corrupt history.');
checkSame($structurallyCorruptHistory, (string) file_get_contents($root . '/.kaly-tests/failed.json'), 'A restricted run cannot erase unreadable failure history.');
file_put_contents($root . '/.kaly-tests/failed.json', $historyBefore);

git($root, ['rm', 'tests/Booking/Worker.test.php']);
git($root, ['rm', 'tests/resources.php']);
git($root, ['commit', '-m', 'remove failing worker']);

$result = cli($root, ['--tests=tests/Booking']);
checkSame(0, $result['exit'], 'A restricted full run succeeds after removing the failure.');
$marker = historyMarker($root);
checkSame('worker_lifecycle', $marker['reasons'][0] ?? null, 'A restricted successful run keeps the marker.');

file_put_contents($root . '/.kaly-tests/failed.json', $structurallyCorruptHistory);
$result = cli($root, ['--tests=tests']);
checkSame(0, $result['exit'], 'A full run succeeds after removing the failure.');
checkContains('Invalid failure history rebuilt after a complete unrestricted validation:', $result['stderr'], 'Automatic corrupt-history reconstruction is explicit.');
checkSame(null, historyMarker($root), 'A successful unrestricted full run clears the marker.');
$rebuiltHistory = json_decode((string) file_get_contents($root . '/.kaly-tests/failed.json'), true);
checkSame(2, $rebuiltHistory['version'] ?? null, 'A successful unrestricted full run rebuilds valid failure history.');
checkSame([], $rebuiltHistory['failed'] ?? null, 'Rebuilt history contains only the validated failure state.');
checkSame([], glob($root . '/.kaly-tests/*tmp-*') ?: [], 'History reconstruction leaves no temporary file.');

[$root] = repository(true);
put($root, 'tests/Booking/Skipped.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\test;

return [
    test('platform-specific behavior', function (): void {})->skip('not this platform'),
];
PHP);
mkdir($root . '/.kaly-tests');
file_put_contents($root . '/.kaly-tests/failed.json', $structurallyCorruptHistory);
$result = cli($root, ['--tests=tests']);
checkSame(0, $result['exit'], 'A successful run containing skips still exits successfully.');
checkContains('Invalid failure history:', $result['stderr'], 'The skipped run still reports corrupt history.');
check(!str_contains($result['stderr'], 'rebuilt after a complete unrestricted validation'), 'A run containing skips does not rebuild corrupt history.');
checkSame($structurallyCorruptHistory, (string) file_get_contents($root . '/.kaly-tests/failed.json'), 'Skipped cases cannot authorize replacing corrupt history.');

[$root] = repository(true);
unlink($root . '/tests/selection.php');
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'drop selection file']);

$seed = new FailedHistory($root . '/.kaly-tests/failed.json');
$seed->snapshot();
$seed->update([], false, [], [], new RunOutcome('seed', ['worker_lifecycle'], false));

$result = cli($root, ['--tests=tests/Booking']);
checkSame(0, $result['exit'], 'A restricted run succeeds without a selection file.');
$marker = historyMarker($root);
checkSame('seed', $marker['runId'] ?? null, 'A restricted run cannot clear the marker without a selection file.');

$result = cli($root, ['--tests=tests']);
checkSame(0, $result['exit'], 'The default tests inventory succeeds without a selection file.');
checkSame(null, historyMarker($root), 'The default tests inventory clears the marker without a selection file.');

[$root] = repository(true);
$reportPath = sys_get_temp_dir() . '/kaly-selection-report-' . bin2hex(random_bytes(5)) . '.json';

$result = cli($root, ['--tests=tests', '--changed', '--plan', '--json=' . $reportPath]);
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
$result = cli($root, ['--tests=tests', '--plan', '--json=' . $planPath]);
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
check(!is_file($root . '/.kaly-tests/failed.json'), '--plan does not create the failure history.');

$result = cli($root, ['--tests=tests', '--requires=missing', '--plan', '--json=' . $planPath]);
checkSame(0, $result['exit'], 'A filtered empty plan exits successfully.');
$plan = json_decode((string) file_get_contents($planPath), true);
checkSame('plan', $plan['kind'] ?? null, 'A filtered plan is still a plan document.');
checkSame([], $plan['tests'] ?? null, 'A filtered plan lists no test.');
checkSame('excluded_by_filters', $plan['emptyReason'] ?? null, 'A filtered plan reports the exclusion.');

$result = cli($root, ['--tests=tests', '--filter=booking', '--requires=missing', '--plan', '--json=' . $planPath]);
checkSame(0, $result['exit'], 'A matching --filter emptied by another filter remains an empty success.');
$plan = json_decode((string) file_get_contents($planPath), true);
checkSame('excluded_by_filters', $plan['emptyReason'] ?? null, 'The combined-filter empty reason is explicit.');
$result = cli($root, ['--tests=tests', '--filter=absent', '--requires=missing', '--plan']);
checkSame(2, $result['exit'], 'An unmatched --filter remains an error before other filters.');
checkContains('--filter did not match any test case.', $result['stderr'], 'The unmatched-filter error is explicit with combined filters.');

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

$shapePath = sys_get_temp_dir() . '/kaly-plan-shape-' . bin2hex(random_bytes(5)) . '.json';
$shapeJunit = $planRoot . '/plan.xml';
$result = cli($planRoot, ['--tests=tests', '--plan', '--json=' . $shapePath, '--junit=' . $shapeJunit]);
checkSame(0, $result['exit'], 'A plan with a dataset, a tagged resource and a skipped definition exits successfully.');
check(!is_file($planRoot . '/plan-acquired.txt'), 'A plan does not acquire resources: the factory marker is absent.');
check(!is_file($shapeJunit), 'A plan does not write a JUnit report.');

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

// A report must never overwrite the failure history: a plan would poison the
// store for the next --changed run and lose the failures to reselect. The
// collision is rejected before anything is written, for plans and runs.
$historyRoot = sys_get_temp_dir() . '/kaly-plan-history-' . bin2hex(random_bytes(5));
mkdir($historyRoot, 0o777, true);
SmokeState::$fixtures[] = $historyRoot;

put($historyRoot, 'tests/Pass.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('passes', function (): void {
        expect(1)->toBe(1);
    }),
];
PHP);
$historyContent = "{\"sentinel\":true}\n";
put($historyRoot, 'failed.json', $historyContent);

$result = cli($historyRoot, ['--tests=tests', '--failed-history=failed.json', '--plan', '--json=failed.json']);
checkSame(2, $result['exit'], 'A plan cannot overwrite the failure history.');
checkContains('would overwrite the failure history', $result['stderr'], 'The collision is reported as a configuration error.');
checkSame($historyContent, (string) file_get_contents($historyRoot . '/failed.json'), 'A rejected plan leaves the failure history untouched.');

$result = cli($historyRoot, ['--tests=tests', '--failed-history=failed.json', '--filter=nomatch', '--plan', '--json=failed.json']);
checkSame(2, $result['exit'], 'An empty plan cannot overwrite the failure history either.');

$result = cli($historyRoot, ['--tests=tests', '--failed-history=failed.json', '--plan', '--json=./failed.json']);
checkSame(2, $result['exit'], 'The collision check resolves relative path aliases.');

$result = cli($historyRoot, ['--tests=tests', '--failed-history=failed.json', '--plan', '--json=plan.json']);
checkSame(0, $result['exit'], 'A distinct report path is accepted.');
checkSame($historyContent, (string) file_get_contents($historyRoot . '/failed.json'), 'A plan with a distinct report path leaves the history untouched.');
unlink($historyRoot . '/plan.json');

$result = cli($historyRoot, ['--tests=tests', '--failed-history=failed.json', '--junit=failed.json']);
checkSame(2, $result['exit'], 'A run cannot overwrite the failure history with JUnit either.');

[$fallbackRoot] = repository(true);
put($fallbackRoot, 'composer.lock', "{\"changed\": true}\n");
$result = cli($fallbackRoot, ['--tests=tests', '--changed', '--plan', '--json=' . $planPath]);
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
$result = cli($noGit, ['--tests=tests', '--changed', '--plan']);
checkSame(2, $result['exit'], '--changed outside a Git repository fails explicitly.');
checkContains('Git', $result['stderr'], 'The Git failure is reported.');

// ---------------------------------------------------------------------------
// Failure history per composition
// ---------------------------------------------------------------------------

[$root] = repository(true);
put($root, 'tests/Composition.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('fails on purpose', function (): void {
        expect(1)->toBe(2);
    }),
];
PHP);
put($root, 'tests/alt.resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create();
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'composition']);

$result = cli($root, ['--tests=tests']);
checkSame(1, $result['exit'], 'The default composition fails on the failing case.');
check(is_file($root . '/.kaly-tests/failed.json'), 'The default composition uses the shared history.');
check(
    !is_dir($root . '/.kaly-tests/compositions'),
    'The default composition creates no composition history.',
);
$shared = (string) file_get_contents($root . '/.kaly-tests/failed.json');
checkContains('fails on purpose', $shared, 'The shared history records the failure.');

$result = cli($root, ['--tests=tests', '--resources=tests/alt.resources.php']);
checkSame(1, $result['exit'], 'The alternative composition fails on the same case.');
$compositionMatches = glob($root . '/.kaly-tests/compositions/tests-alt.resources-*.json') ?: [];
checkSame(1, count($compositionMatches), 'A non-conventional resources file gets its own history.');
$composition = $compositionMatches[0];
checkContains('fails on purpose', (string) file_get_contents($composition), 'The composition history records the failure.');
checkSame($shared, (string) file_get_contents($root . '/.kaly-tests/failed.json'), 'The composition run leaves the shared history untouched.');

put($root, 'config/db/one.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create();
PHP);
put($root, 'config/db-one.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create();
PHP);
$result = cli($root, ['--tests=tests', '--resources=config/db/one.php']);
checkSame(1, $result['exit'], 'The slash composition fails on the same case.');
$result = cli($root, ['--tests=tests', '--resources=config/db-one.php']);
checkSame(1, $result['exit'], 'The hyphenated composition fails on the same case.');
checkSame(
    2,
    count(glob($root . '/.kaly-tests/compositions/config-db-one-*.json') ?: []),
    'Slash and hyphen composition aliases never share a failure-history file.',
);

put($root, 'config/cache', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create();
PHP);
put($root, 'config/cache.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create();
PHP);
$result = cli($root, ['--tests=tests', '--resources=config/cache']);
checkSame(1, $result['exit'], 'The extensionless composition fails on the same case.');
$result = cli($root, ['--tests=tests', '--resources=config/cache.php']);
checkSame(1, $result['exit'], 'The PHP-suffixed composition fails on the same case.');
checkSame(
    2,
    count(glob($root . '/.kaly-tests/compositions/config-cache-*.json') ?: []),
    'Extensionless and PHP-suffixed compositions never share a failure-history file.',
);

$result = cli($root, ['--tests=tests', '--failed-history=var/custom.json']);
checkSame(1, $result['exit'], 'The explicit history run fails on the same case.');
check(is_file($root . '/var/custom.json'), 'An explicit --failed-history wins over the composition path.');

[$preferencesRoot] = repository(true);
put($preferencesRoot, 'tests/Failure.test.php', <<<'PHP'
    <?php

    return \Kaly\Tests\test('fails', static function (): void {
        \Kaly\Tests\expect(false)->toBeTrue();
    });
    PHP);
put($preferencesRoot, 'tests/config.php', '<?php return ["failedHistory" => false];');
$result = cli($preferencesRoot, ['--tests=tests']);
checkSame(1, $result['exit'], 'The configured run still executes and reports the failure.');
check(!is_file($preferencesRoot . '/.kaly-tests/failed.json'), 'Project configuration disables the history store.');
$result = cli($preferencesRoot, ['--failed-history']);
checkSame(1, $result['exit'], 'Explicit history does not change the test result.');
$preferencesHistory = $preferencesRoot . '/.kaly-tests/failed.json';
check(is_file($preferencesHistory), 'A bare --failed-history enables the default store.');
$result = cli($preferencesRoot, ['--failed-history=custom.json']);
checkSame(1, $result['exit'], 'A custom history path does not change the test result.');
check(is_file($preferencesRoot . '/custom.json'), 'A history path enables the custom store.');
$result = cli($preferencesRoot, ['--failed-history=disabled.json', '--no-failed-history']);
checkSame(1, $result['exit'], 'Disabling explicit history leaves the test result intact.');
check(!is_file($preferencesRoot . '/disabled.json'), 'The disable flag still prevents writing an explicit path.');
$result = cli($preferencesRoot, ['--json=tests/config.php']);
checkSame(2, $result['exit'], 'A report cannot overwrite the preferences.');
put($preferencesRoot, 'tests/config.php', '<?php return ["failedHistory" => null];');
$result = cli($preferencesRoot, []);
checkSame(2, $result['exit'], 'An invalid preference fails the invocation.');
checkContains(
    'failedHistory must be a boolean',
    $result['stderr'],
    'The configuration error identifies the preference.',
);
$result = cli($preferencesRoot, ['--help']);
checkSame(0, $result['exit'], 'Help is available even with invalid preferences.');

// The resolved file decides, not the way the command is typed.
put($root, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create();
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'main resources file']);

$result = cli($root, ['--tests=tests']);
checkSame(1, $result['exit'], 'The main resources file run fails on the same case.');
check(
    !is_file($root . '/.kaly-tests/compositions/tests-resources.json'),
    'An implicitly resolved main resources file keeps the shared history.',
);

$result = cli($root, ['--tests=tests', '--resources=tests/resources.php']);
check(
    !is_file($root . '/.kaly-tests/compositions/tests-resources.json'),
    'An explicitly passed main resources file keeps the same shared history.',
);

put($root, 'tests/Nested/Ok.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('nested passes', function (): void {
        expect(1)->toBe(1);
    }),
];
PHP);
put($root, 'tests/Nested/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create();
PHP);
git($root, ['add', '-A']);
git($root, ['commit', '-m', 'nested resources file']);

$result = cli($root, ['--tests=tests/Nested']);
checkSame(0, $result['exit'], 'The nested inventory run succeeds.');
check(
    count(glob($root . '/.kaly-tests/compositions/tests-Nested-resources-*.json') ?: []) === 1,
    'A nested resources file is a distinct composition, implicit or not.',
);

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
$result = cli($root, ['--tests=tests', '--no-failed-history']);
check($result['exit'] !== 0, 'A successful exit inside a test cannot mask a failed run.');
checkContains('exited before completion', $result['stderr'], 'The incomplete sequential run is explicit.');

completeContractHarness('selection');
