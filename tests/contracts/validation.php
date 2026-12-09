<?php

declare(strict_types=1);

/**
 * Independent contract harness for experimental incremental validation.
 *
 * Uses CLI black-box scenarios and explicit checks; the runner is never used
 * to judge its own validation behavior.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Harness.php';

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if ($expectedAssertions !== false && (string) ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: zend.assertions mismatch in validation harness.' . "\n");
    exit(1);
}

echo 'Validation contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string} */
function runCli(string $cwd, array $args, array $phpArgs = []): array
{
    $bin = dirname(__DIR__, 2) . '/bin/kaly-tests';

    return runProcess(array_merge([PHP_BINARY], $phpArgs, [$bin], $args), $cwd);
}

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string, json: array<array-key, mixed>} */
function runJson(string $cwd, array $args, array $phpArgs = []): array
{
    $report = $cwd . '/run-report.json';

    if (is_file($report)) {
        unlink($report);
    }

    $result = runCli($cwd, array_merge($args, ['--json=run-report.json']), $phpArgs);
    $decoded = json_decode((string) file_get_contents($report), true);
    check(is_array($decoded), 'JSON report must decode for: ' . implode(' ', $args) . "\n" . $result['stdout'] . $result['stderr']);
    $result['json'] = $decoded;

    return $result;
}

function subjectCode(int $value = 42, string $marker = ''): string
{
    return <<<PHP
<?php
declare(strict_types=1);
namespace CacheFixture;

// {$marker}
final class Subject
{
    public static function value(): int
    {
        return {$value};
    }
}
PHP;
}

function makeProject(): string
{
    $root = makeTempDir('kaly-validation-contract-');
    putFile($root, 'bootstrap.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);
PHP_FIXTURE);
    putFile($root, 'src/Subject.php', subjectCode());
    putFile($root, 'src/Unrelated.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace CacheFixture;

final class Unrelated
{
    public static function value(): int
    {
        return 1;
    }
}
PHP_FIXTURE);
    putFile($root, 'src/MappedInput.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace CacheFixture;

final class MappedInput
{
}
PHP_FIXTURE);
    putFile($root, 'tests/evidence.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('validated subject', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    }),
];
PHP_FIXTURE);
    putFile($root, 'tests/unrelated.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('unrelated subject', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Unrelated::value())->toBe(1);
    }),
];
PHP_FIXTURE);
    putFile($root, 'tests/selection.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

return SelectionConfig::create()
    ->tests('tests')
    ->map('src/Subject.php', 'tests/evidence.test.php')
    ->map('src/MappedInput.php', 'tests/evidence.test.php')
    ->map('src/Unrelated.php', 'tests/unrelated.test.php');
PHP_FIXTURE);
    putFile($root, '.gitignore', "vendor/
node_modules/
.worktrees/
.env.local
");
    $gitInit = runProcess(['git', 'init', '-q'], $root);
    checkSame(0, $gitInit['exit'], 'The incremental fixture is a Git workspace.');

    return $root;
}

/** @return array{scopes: array<string, mixed>, compatibility: array<string, mixed>} */
function readState(string $root): array
{
    $state = readJson($root . '/.kaly-tests/incremental.json');
    check(is_array($state['scopes'] ?? null), 'Incremental state contains a scopes object.');

    return [
        'scopes' => $state['scopes'],
        'compatibility' => is_array($state['compatibility'] ?? null) ? $state['compatibility'] : [],
    ];
}

$root = makeProject();
putFile($root, 'bootstrap-alt.php', (string) file_get_contents($root . '/bootstrap.php'));
putFile($root, 'tests/selection-alt.php', (string) file_get_contents($root . '/tests/selection.php'));
$baseArgs = ['--bootstrap=bootstrap.php', '--incremental', '--no-failed-history'];

$first = runJson($root, $baseArgs);
checkSame(0, $first['exit'], 'Initial incremental validation succeeds.');
checkSame(2, count(readState($root)['scopes']), 'Initial successful run publishes one record per test file.');
checkSame(2, $first['json']['totals']['assertions'] ?? null, 'Initial run reports fresh assertions.');

$second = runJson($root, $baseArgs);
checkSame(0, $second['exit'], 'No-change incremental validation succeeds.');
checkSame(0, $second['json']['totals']['assertions'] ?? null, 'A reused result does not become a fresh assertion count.');
$evidenceCases = array_values(array_filter(
    $second['json']['tests'],
    static fn (array $case): bool => str_starts_with((string) $case['id'], 'tests/evidence.test.php::'),
));
checkSame('validation-reuse', $evidenceCases[0]['evidenceStatus'] ?? null, 'Unchanged validation is explicitly reported as reused.');
checkSame('incremental-state', $evidenceCases[0]['evidenceSource'] ?? null, 'Reuse provenance names the local incremental state.');

putFile($root, '.worktrees/nested/irrelevant.php', '<?php // hidden worktree state');
putFile($root, 'vendor/package/irrelevant.php', '<?php // dependency state');
$excludedDirectories = runJson($root, $baseArgs);
checkSame(0, $excludedDirectories['json']['totals']['assertions'] ?? null, 'Git-ignored worktree and dependency directory changes do not invalidate validation.');
check(!array_key_exists('./vendor/package/irrelevant.php', readJson($root . '/.kaly-tests/incremental.json')['snapshot']), 'An ignored untracked vendor file stays outside the snapshot boundary.');

putFile($root, '.env.local', 'PERSONAL_SETTING=changed');
$ignoredLocalEnvironment = runJson($root, $baseArgs);
checkSame(0, $ignoredLocalEnvironment['json']['totals']['assertions'] ?? null, 'An ignored local environment file does not participate in validation input fingerprinting.');

putFile($root, '.github/workflows/validation.yml', 'name: validation');
$trackedHiddenInput = runJson($root, $baseArgs);
checkSame(2, $trackedHiddenInput['json']['totals']['assertions'] ?? null, 'A non-ignored hidden project file is inside the Git snapshot boundary.');
check(array_key_exists('./.github/workflows/validation.yml', readJson($root . '/.kaly-tests/incremental.json')['snapshot']), 'The non-ignored hidden project file is fingerprinted.');

putFile($root, 'vendor/package/tracked.php', '<?php // tracked dependency fixture');
$forceAdd = runProcess(['git', 'add', '-f', '--', 'vendor/package/tracked.php'], $root);
checkSame(0, $forceAdd['exit'], 'The ignored tracked-file fixture can be staged.');
$trackedIgnoredInput = runJson($root, $baseArgs);
checkSame(2, $trackedIgnoredInput['json']['totals']['assertions'] ?? null, 'A tracked file remains in the snapshot even when its path matches ignore rules.');
check(array_key_exists('./vendor/package/tracked.php', readJson($root . '/.kaly-tests/incremental.json')['snapshot']), 'The tracked ignored file is fingerprinted.');

$stageHidden = runProcess(['git', 'add', '--', '.github/workflows/validation.yml'], $root);
checkSame(0, $stageHidden['exit'], 'The hidden input fixture can be tracked.');
unlink($root . '/.github/workflows/validation.yml');
$deletedInput = runJson($root, $baseArgs);
checkSame(2, $deletedInput['json']['totals']['assertions'] ?? null, 'A deleted snapshot input is detected by comparison.');

putFile($root, '123', 'numeric root filename');
$numericAdded = runJson($root, $baseArgs);
checkSame(0, $numericAdded['exit'], 'A numeric root filename does not break incremental validation.');
$numericReused = runJson($root, $baseArgs);
checkSame(0, $numericReused['json']['totals']['assertions'] ?? null, 'A numeric root filename can remain unchanged across reused runs.');

$deleteRoot = makeProject();
$stageMappedInput = runProcess(['git', 'add', '--', 'src/MappedInput.php'], $deleteRoot);
checkSame(0, $stageMappedInput['exit'], 'The mapped deletion fixture can be tracked.');
checkSame(0, runJson($deleteRoot, $baseArgs)['exit'], 'The mapped deletion fixture starts from a validated state.');
unlink($deleteRoot . '/src/MappedInput.php');
$deletedMappedSource = runJson($deleteRoot, $baseArgs);
checkSame(0, $deletedMappedSource['exit'], 'Deleting an unused mapped source still executes the passing tests.');
checkSame(2, $deletedMappedSource['json']['totals']['assertions'] ?? null, 'A deleted mapped source is classified as a deletion and keeps conservative source-deletion widening.');
check(!array_key_exists('./src/MappedInput.php', readJson($deleteRoot . '/.kaly-tests/incremental.json')['snapshot']), 'A physically absent tracked file is omitted from the new snapshot.');
putFile($deleteRoot, 'src/MappedInput.php', (string) file_get_contents($root . '/src/MappedInput.php'));
$restoredMappedSource = runJson($deleteRoot, $baseArgs);
checkSame(1, $restoredMappedSource['json']['totals']['assertions'] ?? null, 'Re-adding a previously deleted mapped source is detected as a later addition.');

putFile($root, 'src/Unrelated.php', str_replace('return 1;', 'return 1; // unrelated', (string) file_get_contents($root . '/src/Unrelated.php')));
$unrelated = runJson($root, $baseArgs);
checkSame(0, $unrelated['exit'], 'An unrelated change keeps the run successful.');
$unrelatedEvidence = array_values(array_filter(
    $unrelated['json']['tests'],
    static fn (array $case): bool => str_starts_with((string) $case['id'], 'tests/evidence.test.php::'),
));
checkSame('validation-reuse', $unrelatedEvidence[0]['evidenceStatus'] ?? null, 'An unrelated mapped change retains the independent validation record.');
$unrelatedOther = array_values(array_filter(
    $unrelated['json']['tests'],
    static fn (array $case): bool => str_starts_with((string) $case['id'], 'tests/unrelated.test.php::'),
));
checkSame('executed', $unrelatedOther[0]['evidenceStatus'] ?? null, 'The affected unrelated file executes freshly.');

putFile($root, 'src/Subject.php', subjectCode(42, 'relevant-change'));
$relevant = runJson($root, $baseArgs);
checkSame(0, $relevant['exit'], 'A relevant change is validated freshly and successfully.');
$relevantEvidence = array_values(array_filter(
    $relevant['json']['tests'],
    static fn (array $case): bool => str_starts_with((string) $case['id'], 'tests/evidence.test.php::'),
));
checkSame('executed', $relevantEvidence[0]['evidenceStatus'] ?? null, 'A relevant input change prevents reuse.');

putFile($root, 'src/Subject.php', subjectCode(41, 'failing-change'));
$failure = runJson($root, $baseArgs);
checkSame(1, $failure['exit'], 'A relevant failure fails the incremental run.');
$afterFailure = readState($root)['scopes'];
check(!isset($afterFailure['tests/evidence.test.php']), 'A failed attempted scope is invalidated instead of keeping its older success reusable.');
check(isset($afterFailure['tests/unrelated.test.php']), 'A failure in one file does not invalidate an unaffected independent file.');

putFile($root, 'src/Subject.php', subjectCode());
$recovery = runJson($root, $baseArgs);
checkSame(0, $recovery['exit'], 'Correcting the input recovers the incremental run.');
check(isset(readState($root)['scopes']['tests/evidence.test.php']), 'Successful revalidation publishes the recovered file record.');

$statePath = $root . '/.kaly-tests/incremental.json';
$stateDocument = readJson($statePath);
$stateDocument['scopes']['tests/evidence.test.php']['cases'][0]['id'] = 'tests/evidence.test.php::obsolete case';
file_put_contents($statePath, json_encode($stateDocument, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$caseMismatch = runJson($root, $baseArgs);
$caseMismatchEvidence = array_values(array_filter(
    $caseMismatch['json']['tests'],
    static fn (array $case): bool => str_starts_with((string) $case['id'], 'tests/evidence.test.php::'),
));
checkSame('executed', $caseMismatchEvidence[0]['evidenceStatus'] ?? null, 'A record whose case inventory differs from the current plan executes freshly.');

file_put_contents($root . '/.kaly-tests/incremental.json', '{corrupt');
$corrupt = runJson($root, $baseArgs);
checkSame(0, $corrupt['exit'], 'Corrupt incremental state falls back to fresh execution.');
checkSame(2, $corrupt['json']['totals']['assertions'] ?? null, 'Corrupt state is not reused as valid evidence.');

putFile($root, 'tests/incremental.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    'epoch' => 'one',
    'services' => [],
];
PHP_FIXTURE);
$epochOne = runJson($root, $baseArgs);
checkSame(0, $epochOne['exit'], 'A compatible epoch validates successfully.');
putFile($root, 'tests/incremental.php', str_replace("'epoch' => 'one'", "'epoch' => 'two'", (string) file_get_contents($root . '/tests/incremental.php')));
$epochTwo = runJson($root, $baseArgs);
checkSame(0, $epochTwo['exit'], 'An epoch change validates successfully.');
checkSame(2, $epochTwo['json']['totals']['assertions'] ?? null, 'An epoch change invalidates previous validation records.');

putFile($root, 'tests/incremental.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    'php' => '99.99',
    'epoch' => 'two',
    'services' => [],
];
PHP_FIXTURE);
$wrongPhp = runJson($root, $baseArgs);
checkSame(0, $wrongPhp['exit'], 'A known incompatible PHP contract falls back to fresh execution without failing the tests.');
checkSame(2, $wrongPhp['json']['totals']['assertions'] ?? null, 'A known incompatible environment is always a reuse miss.');

putFile($root, 'tests/incremental.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    'epoch' => 'two',
    'services' => [],
];
PHP_FIXTURE);
$afterWrongPhp = runJson($root, $baseArgs);
checkSame(0, $afterWrongPhp['exit'], 'The project recovers after an incompatible-environment run.');
checkSame(2, $afterWrongPhp['json']['totals']['assertions'] ?? null, 'An incompatible-environment attempt does not leave older successes reusable.');

$alternateBootstrap = runJson($root, array_merge($baseArgs, ['--bootstrap=bootstrap-alt.php']));
checkSame(2, $alternateBootstrap['json']['totals']['assertions'] ?? null, 'Switching the resolved bootstrap invalidates incremental reuse.');
$alternateSelection = runJson($root, array_merge($baseArgs, ['--bootstrap=bootstrap-alt.php', '--selection=tests/selection-alt.php']));
checkSame(2, $alternateSelection['json']['totals']['assertions'] ?? null, 'Switching the resolved selection configuration invalidates incremental reuse.');

$bootstrapMutationRoot = makeProject();
checkSame(0, runJson($bootstrapMutationRoot, $baseArgs)['exit'], 'The definition-loading mutation fixture starts from a validated state.');
putFile($bootstrapMutationRoot, 'bootstrap.php', (string) file_get_contents($bootstrapMutationRoot . '/bootstrap.php') . <<<'PHP_FIXTURE'

if (!is_file(__DIR__ . '/.kaly-tests/bootstrap-mutated')) {
    file_put_contents(__DIR__ . '/.kaly-tests/bootstrap-mutated', 'done');
    file_put_contents(
        __DIR__ . '/src/Subject.php',
        str_replace('return 42;', 'return 42; // mutated during bootstrap', (string) file_get_contents(__DIR__ . '/src/Subject.php')),
    );
}
PHP_FIXTURE);
$bootstrapMutation = runJson($bootstrapMutationRoot, $baseArgs);
checkSame(1, $bootstrapMutation['exit'], 'A mutation during project definition loading prevents publication.');
checkSame([], readState($bootstrapMutationRoot)['scopes'], 'A mutation after the pre-loading baseline invalidates reusable state.');

$overwriteState = runCli($root, ['--bootstrap=bootstrap.php', '--incremental', '--json=.kaly-tests/incremental.json']);
checkSame(2, $overwriteState['exit'], 'A report output cannot overwrite incremental state.');
$overwriteLock = runCli($root, ['--bootstrap=bootstrap.php', '--incremental', '--events=.kaly-tests/incremental.json.lock']);
checkSame(2, $overwriteLock['exit'], 'An event output cannot overwrite the incremental state lock.');
$earlyInvalid = runCli($root, ['--bootstrap=missing-bootstrap.php', '--incremental', '--changed']);
checkSame(2, $earlyInvalid['exit'], 'Incompatible incremental options are rejected before project loading.');
checkContains('--incremental cannot be combined', $earlyInvalid['stderr'], 'The early incremental option error is explicit.');

$noGitRoot = makeProject();
check(removeTree($noGitRoot . '/.git'), 'The no-Git fixture can remove its repository metadata.');
$noGit = runCli($noGitRoot, $baseArgs);
checkSame(2, $noGit['exit'], 'Incremental validation outside a Git worktree fails explicitly.');
checkContains('--incremental requires a usable Git worktree', $noGit['stderr'], 'The no-Git diagnostic is explicit.');

$externalTargetRoot = makeTempDir('kaly-validation-external-target-');
putFile($externalTargetRoot, 'outside.php', '<?php // external input');
$symlinkRoot = makeProject();
set_error_handler(static fn (): bool => true);
try {
    $externalLinkCreated = symlink($externalTargetRoot . '/outside.php', $symlinkRoot . '/src/External.php');
} finally {
    restore_error_handler();
}

if ($externalLinkCreated) {
    $externalLinkRun = runCli($symlinkRoot, $baseArgs);
    checkSame(2, $externalLinkRun['exit'], 'Incremental validation refuses an external symlink.');
    checkContains('uncontrolled symlinks: src/External.php', $externalLinkRun['stderr'], 'The external-symlink refusal is explicit.');

    $nestedLinkRoot = makeProject();
    file_put_contents($nestedLinkRoot . '/.gitignore', (string) file_get_contents($nestedLinkRoot . '/.gitignore') . "ignored/\n");
    mkdir($nestedLinkRoot . '/ignored');
    symlink($externalTargetRoot . '/outside.php', $nestedLinkRoot . '/ignored/Inner.php');
    symlink($nestedLinkRoot . '/ignored/Inner.php', $nestedLinkRoot . '/src/Chain.php');
    $nestedLinkRun = runCli($nestedLinkRoot, $baseArgs);
    checkSame(2, $nestedLinkRun['exit'], 'Incremental validation refuses an external symlink behind an ignored link.');
    checkContains('src/Chain.php', $nestedLinkRun['stderr'], 'The nested external-symlink refusal is explicit.');

    $internalLinkRoot = makeProject();
    $relativeTarget = PHP_OS_FAMILY === 'Windows' ? $internalLinkRoot . '/src/Subject.php' : 'Subject.php';
    symlink($relativeTarget, $internalLinkRoot . '/src/RelativeLink.php');
    symlink($internalLinkRoot . '/src/Subject.php', $internalLinkRoot . '/src/AbsoluteLink.php');
    $internalLinkRun = runCli($internalLinkRoot, $baseArgs);
    checkSame(0, $internalLinkRun['exit'], 'Incremental validation accepts direct links to snapshot-owned files.');

    $ignoredInputRoot = makeProject();
    file_put_contents($ignoredInputRoot . '/.gitignore', (string) file_get_contents($ignoredInputRoot . '/.gitignore') . "ignored/\n");
    putFile($ignoredInputRoot, 'ignored/Inner.php', '<?php // ignored input');
    symlink($ignoredInputRoot . '/ignored/Inner.php', $ignoredInputRoot . '/src/IgnoredFile.php');
    symlink($ignoredInputRoot . '/ignored', $ignoredInputRoot . '/src/IgnoredDir');
    $ignoredInputRun = runCli($ignoredInputRoot, $baseArgs);
    checkSame(2, $ignoredInputRun['exit'], 'Incremental validation refuses links to gitignored internal inputs.');
    checkContains('src/IgnoredFile.php', $ignoredInputRun['stderr'], 'The gitignored file-link refusal is explicit.');
    checkContains('src/IgnoredDir', $ignoredInputRun['stderr'], 'The gitignored directory-link refusal is explicit.');

    $directoryLinkRoot = makeProject();
    putFile($directoryLinkRoot, 'real/Inside.php', '<?php // owned target');
    symlink($directoryLinkRoot . '/real', $directoryLinkRoot . '/src/RealDir');
    $directoryLinkRun = runCli($directoryLinkRoot, $baseArgs);
    checkSame(2, $directoryLinkRun['exit'], 'Incremental validation refuses directory symlinks conservatively.');
    checkContains('src/RealDir', $directoryLinkRun['stderr'], 'The directory-symlink refusal is explicit.');

    $internalChainRoot = makeProject();
    $innerTarget = PHP_OS_FAMILY === 'Windows' ? $internalChainRoot . '/src/Subject.php' : 'Subject.php';
    $chainTarget = PHP_OS_FAMILY === 'Windows' ? $internalChainRoot . '/src/Inner.php' : 'Inner.php';
    symlink($innerTarget, $internalChainRoot . '/src/Inner.php');
    symlink($chainTarget, $internalChainRoot . '/src/Chain.php');
    $internalChainRun = runCli($internalChainRoot, $baseArgs);
    checkSame(2, $internalChainRun['exit'], 'Incremental validation refuses chained symlinks conservatively.');
    checkContains('src/Chain.php', $internalChainRun['stderr'], 'The chained-symlink refusal is explicit.');

    if (PHP_OS_FAMILY !== 'Windows') {
        $complexTargetRoot = makeProject();
        symlink('../src/Subject.php', $complexTargetRoot . '/src/DotDot.php');
        symlink($complexTargetRoot . '//src/./Subject.php', $complexTargetRoot . '/src/Redundant.php');
        $complexTargetRun = runCli($complexTargetRoot, $baseArgs);
        checkSame(2, $complexTargetRun['exit'], 'Incremental validation refuses complex symlink target syntax.');
        checkContains('src/DotDot.php', $complexTargetRun['stderr'], 'The dot-dot target refusal is explicit.');
        checkContains('src/Redundant.php', $complexTargetRun['stderr'], 'The redundant-syntax target refusal is explicit.');
    } else {
        echo "Complex symlink target probe skipped: Windows normalizes or rejects these relative fixtures.\n";
    }

    if (PHP_OS_FAMILY !== 'Windows') {
        $growingCycleRoot = makeProject();
        symlink($growingCycleRoot . '/src/Loop/child', $growingCycleRoot . '/src/Loop');
        $growingCycleRun = runCli($growingCycleRoot, $baseArgs);
        checkSame(2, $growingCycleRun['exit'], 'Incremental validation refuses a symlink that points into itself.');
        checkContains('src/Loop', $growingCycleRun['stderr'], 'The self-referential symlink refusal is explicit.');
    } else {
        echo "Self-referential symlink probe skipped: Windows cannot create this dangling fixture.\n";
    }
} else {
    echo "External symlink incremental probe skipped: symbolic links are unavailable.\n";
}

$probeRoot = makeProject();
putFile($probeRoot, '.env.local', '1');
putFile($probeRoot, 'tests/incremental.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    'epoch' => 'probe-fixture',
    'services' => ['probe' => '1'],
    'serviceProbes' => [
        'probe' => static function (): ?string {
            $value = @file_get_contents(dirname(__DIR__) . '/.env.local');

            return is_string($value) ? trim($value) : null;
        },
    ],
];
PHP_FIXTURE);
checkSame(0, runJson($probeRoot, $baseArgs)['exit'], 'The service-probe fixture starts from validated state.');
putFile($probeRoot, 'tests/evidence.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('validated subject', function (): void {
        file_put_contents(dirname(__DIR__) . '/.env.local', '2');
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    }),
];
PHP_FIXTURE);
$probeChanged = runJson($probeRoot, $baseArgs);
checkSame(1, $probeChanged['exit'], 'A service probe changed during execution prevents publication.');
checkContains('validation inputs changed during execution', $probeChanged['stdout'], 'The service-probe publication failure is explicit.');
checkSame([], readState($probeRoot)['scopes'], 'A changed service probe invalidates reusable state.');

$historyRoot = makeProject();
putFile($historyRoot, 'tests/evidence.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('validated subject', function (): void {
        \Kaly\Tests\expect((int) (getenv('KALY_INCREMENTAL_FIXTURE') ?: 42))->toBe(42);
    }),
];
PHP_FIXTURE);
putFile($historyRoot, 'tests/incremental.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    'epoch' => 'history-fixture',
    'services' => ['probe' => '1'],
    'serviceProbes' => [
        'probe' => static function (): string {
            $trigger = __DIR__ . '/../.kaly-tests/seed-marker';
            if (is_file($trigger)) {
                file_put_contents(__DIR__ . '/../.kaly-tests/failed.json', json_encode([
                    'version' => 2,
                    'generation' => 1,
                    'marker' => ['runId' => 'seed', 'reasons' => ['worker_lifecycle'], 'at' => '2026-01-01T00:00:00+00:00'],
                    'failed' => [],
                    'planning' => [],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }

            return '1';
        },
    ],
];
PHP_FIXTURE);
$historyArgs = ['--bootstrap=bootstrap.php', '--incremental'];
$historyInitial = runJson($historyRoot, $historyArgs);
checkSame(0, $historyInitial['exit'], 'The failure-history fixture starts from successful incremental validation.');
$freshFailure = \Kaly\Tests\TestSupport\run_process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests', '--bootstrap=bootstrap.php'], $historyRoot, ['KALY_INCREMENTAL_FIXTURE' => '41']);
checkSame(1, $freshFailure['exit'], 'A fresh run can fail without source changes through the observed environment.');
$incrementalAfterFailure = runJson($historyRoot, $historyArgs);
$afterFailureEvidence = array_values(array_filter(
    $incrementalAfterFailure['json']['tests'],
    static fn (array $case): bool => str_starts_with((string) $case['id'], 'tests/evidence.test.php::'),
));
checkSame('executed', $afterFailureEvidence[0]['evidenceStatus'] ?? null, 'A recorded fresh failure prevents reuse even without source changes.');
$incrementalRecovered = runJson($historyRoot, $historyArgs);
checkSame(0, $incrementalRecovered['json']['totals']['assertions'] ?? null, 'A recovered failure can be reused after successful revalidation.');

file_put_contents($historyRoot . '/.kaly-tests/failed.json', json_encode([
    'version' => 2,
    'generation' => 1,
    'marker' => ['runId' => 'seed', 'reasons' => ['worker_lifecycle'], 'at' => '2026-01-01T00:00:00+00:00'],
    'failed' => [],
    'planning' => [],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$markerRun = runJson($historyRoot, $historyArgs);
checkSame(2, $markerRun['json']['totals']['assertions'] ?? null, 'An incomplete marker forces incremental validation to execute the full scope freshly.');
checkSame(null, readJson($historyRoot . '/.kaly-tests/failed.json')['marker'] ?? null, 'A fully fresh incremental run may clear the incomplete marker.');

putFile($historyRoot, '.kaly-tests/seed-marker', 'seed');
$reusedMarkerRun = runJson($historyRoot, $historyArgs);
checkSame(0, $reusedMarkerRun['json']['totals']['assertions'] ?? null, 'The reused-marker fixture reuses rather than executing freshly.');
check(is_array(readJson($historyRoot . '/.kaly-tests/failed.json')['marker'] ?? null), 'An incremental run containing reused results cannot clear an incomplete marker.');

$slowRoot = makeProject();
$fast = runCli($slowRoot, $baseArgs);
checkSame(0, $fast['exit'], 'The interruption fixture starts from a validated state.');
putFile($slowRoot, 'tests/evidence.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('validated subject', function (): void {
        file_put_contents(dirname(__DIR__) . '/.kaly-tests/execution-started', 'started');
        sleep(5);
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    }),
];
PHP_FIXTURE);
$startedMarker = $slowRoot . '/.kaly-tests/execution-started';
if (is_file($startedMarker)) {
    unlink($startedMarker);
}
$process = proc_open(
    [PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests', ...$baseArgs],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $slowRoot,
);
check(is_resource($process), 'The interruption fixture starts the CLI process.');
$deadline = microtime(true) + 5.0;
while (!is_file($startedMarker) && microtime(true) < $deadline) {
    usleep(10000);
}
check(is_file($startedMarker), 'The interruption fixture observes test execution before interrupting it.');
proc_terminate($process);
$interruptedStdout = stream_get_contents($pipes[1]);
$interruptedStderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$interruptedExit = proc_close($process);
check($interruptedExit !== 0, 'A killed incremental run does not report success.');
$afterInterrupt = readState($slowRoot)['scopes'];
check(!isset($afterInterrupt['tests/evidence.test.php']), 'A killed supervisor does not leave the attempted scope incorrectly reusable.');

checkSame(2, runCli($root, ['--bootstrap=bootstrap.php', '--incremental', '--changed'])['exit'], '--incremental rejects --changed explicitly.');

completeContractHarness('validation');
