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
    ->map('src/Unrelated.php', 'tests/unrelated.test.php');
PHP_FIXTURE);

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

$slowRoot = makeProject();
$fast = runCli($slowRoot, $baseArgs);
checkSame(0, $fast['exit'], 'The interruption fixture starts from a validated state.');
putFile($slowRoot, 'tests/evidence.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('validated subject', function (): void {
        sleep(5);
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    }),
];
PHP_FIXTURE);
if (PHP_OS_FAMILY !== 'Windows') {
    $interrupted = runProcess(['timeout', '1', PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests', ...$baseArgs], $slowRoot);
    check($interrupted['exit'] !== 0, 'A killed incremental run does not report success.');
    $afterInterrupt = readState($slowRoot)['scopes'];
    check(!isset($afterInterrupt['tests/evidence.test.php']), 'A killed supervisor does not leave the attempted scope incorrectly reusable.');
}

checkSame(2, runCli($root, ['--bootstrap=bootstrap.php', '--incremental', '--changed'])['exit'], '--incremental rejects --changed explicitly.');

echo 'Validation contract harness passed (' . ContractHarnessState::$checks . " checks).\n";
