<?php

declare(strict_types=1);

namespace Kaly\Tests\Contracts\Addressability;

use RuntimeException;

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if (is_string($expectedAssertions) && ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: expected zend.assertions=' . $expectedAssertions . ', got ' . ini_get('zend.assertions') . "\n");

    exit(1);
}

echo 'Addressability contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final class HarnessState
{
    public static int $checks = 0;
}

$fixtures = [];

register_shutdown_function(static function () use (&$fixtures): void {
    set_error_handler(static fn (): bool => true);

    foreach ($fixtures as $directory) {
        removePath($directory);
    }

    restore_error_handler();
});

function check(bool $condition, string $message): void
{
    HarnessState::$checks++;

    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");

        exit(1);
    }
}

function checkSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");

        exit(1);
    }

    HarnessState::$checks++;
}

function checkContains(string $needle, string $haystack, string $message): void
{
    check(str_contains($haystack, $needle), $message . ' (missing: ' . $needle . ')');
}

function removePath(string $path): void
{
    if (is_file($path)) {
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

    rmdir($path);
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

/** @return array{exit: int, stdout: string, stderr: string} */
function cli(string $root, array $arguments): array
{
    $mainRoot = dirname(__DIR__, 2);
    $command = array_merge([PHP_BINARY, $mainRoot . '/bin/kaly-tests'], $arguments);
    $errorFile = tempnam(sys_get_temp_dir(), 'kaly-addressability-');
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

/** @return array<string, mixed> */
function jsonDocument(string $path): array
{
    $document = json_decode((string) file_get_contents($path), true);

    if (!is_array($document)) {
        throw new RuntimeException('Invalid JSON document: ' . $path);
    }

    return $document;
}

function lineOf(string $file, string $needle): int
{
    $lines = file($file, FILE_IGNORE_NEW_LINES);

    if (!is_array($lines)) {
        throw new RuntimeException('Cannot read lines: ' . $file);
    }

    foreach ($lines as $index => $line) {
        if (str_contains($line, $needle)) {
            return $index + 1;
        }
    }

    throw new RuntimeException('Line not found in ' . $file . ': ' . $needle);
}

/** @param list<string> $ids */
function checkIds(array $ids, string $stdout, string $message): void
{
    foreach ($ids as $id) {
        checkContains($id, $stdout, $message);
    }
}

$root = sys_get_temp_dir() . '/kaly-addressability-' . bin2hex(random_bytes(5));
mkdir($root, 0o777, true);
$fixtures[] = $root;

put($root, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

final class AcquisitionProbe
{
}

return ResourceDefinitions::create()
    ->factory(AcquisitionProbe::class, static function (): AcquisitionProbe {
        file_put_contents(__DIR__ . '/acquired.txt', 'acquired');

        return new AcquisitionProbe();
    });
PHP);

put($root, 'tests/Addressing/shared-callback.php', <<<'PHP'
<?php
declare(strict_types=1);

return function (): void {
    \Kaly\Tests\expect('shared')->toBe('shared');
};
PHP);

put($root, 'tests/Addressing/Target.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

$shared = require __DIR__ . '/shared-callback.php';

return [
    test('inline multiline', function (): void {
        expect(1)->toBe(1);
    }),
    test('arrow passes', fn () => expect(2)->toBe(2)),
    test('shared callback', $shared),
    test('exact alpha', function (): void {
        expect('alpha')->toBe('alpha');
    }),
    test('exact alpha suffix', function (): void {
        expect('alpha suffix')->toBe('alpha suffix');
    }),
    test('regex (one)', function (): void {
        expect('regex one')->toBe('regex one');
    }),
    test('regex one', function (): void {
        expect('regex plain')->toBe('regex plain');
    }),
    test('dataset cases', function (int $value): void {
        expect($value)->toBe($value);
    })->with(['value' => 1])->withNamed('named', ['value' => 2]),
];
PHP);

put($root, 'tests/Addressing/Other.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

file_put_contents(__DIR__ . '/other-loaded.txt', 'loaded');

return test('other passes', function (): void {
    expect(1)->toBe(1);
});
PHP);

put($root, 'tests/Addressing/ResourceTarget.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return test('resource target passes', function (AcquisitionProbe $probe): void {
    expect($probe)->toBeInstanceOf(AcquisitionProbe::class);
});
PHP);

put($root, 'tests/Addressing/AmbiguousLine.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [test('same line one', fn () => expect(1)->toBe(1)), test('same line two', fn () => expect(1)->toBe(1))];
PHP);

put($root, 'tests/Addressing/IdentityCollision.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('shared', function (): void {
        expect(1)->toBe(1);
    })->withNamed('child'),
    test('shared::child', function (): void {
        expect(1)->toBe(1);
    })->withNamed('case'),
];
PHP);

put($root, 'tests/Addressing/Failing.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return test('failing case', function (): void {
    expect(1)->toBe(2);
});
PHP);

put($root, 'tests/Addressing/HistoryPassFail.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('history passing', function (): void {
        expect(1)->toBe(1);
    }),
    test('history failing', function (): void {
        expect(1)->toBe(2);
    }),
];
PHP);

put($root, 'tests/Addressing/HistoryPlanning.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('planning passing', function (): void {
        expect(1)->toBe(1);
    }),
    test('planning broken', function (UnknownHistoryResource $resource): void {
        expect($resource)->toBeInstanceOf(UnknownHistoryResource::class);
    }),
];
PHP);

put($root, 'tests/Decoy/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;

file_put_contents(__DIR__ . '/decoy-loaded.txt', 'loaded');

return ResourceDefinitions::create();
PHP);

put($root, 'tests/Addressing/WhitespaceTarget.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return test(' spaced identity ', function (): void {
    expect(true)->toBeTrue();
});
PHP);

put($root, 'tests/Addressing/CollisionDatasetFirst.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('shared', function (int $value): void {
        expect($value)->toBe(1);
    })->withNamed('child', ['value' => 1]),
    test('shared::child', function (): void {
        expect(true)->toBeTrue();
    }),
];
PHP);

put($root, 'tests/Addressing/CollisionDefinitionFirst.test.php', <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('shared::child', function (): void {
        expect(true)->toBeTrue();
    }),
    test('shared', function (int $value): void {
        expect($value)->toBe(1);
    })->withNamed('child', ['value' => 1]),
];
PHP);

$initialMoving = <<<'PHP'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return test('moving identity', function (): void {
    expect(1)->toBe(1);
});
PHP;

put($root, 'tests/Addressing/Moving.test.php', $initialMoving);
put($root, 'other/Outside.test.php', "<?php\n");

$target = 'tests/Addressing/Target.test.php';
$targetFile = $root . '/' . $target;
$inlineDeclaration = lineOf($targetFile, "test('inline multiline'");
$inlineBody = lineOf($targetFile, 'expect(1)->toBe(1);');
$arrowLine = lineOf($targetFile, "test('arrow passes'");
$sharedDeclaration = lineOf($targetFile, "test('shared callback'");
$datasetDeclaration = lineOf($targetFile, "test('dataset cases'");
$datasetBody = lineOf($targetFile, 'expect($value)->toBe($value);');

// File selection discovers one file only and exposes navigation metadata.
$result = cli($root, [$target, '--plan', '--json=plan.json']);
checkSame(0, $result['exit'], 'A positional file target plans successfully.');
check(!is_file($root . '/tests/Addressing/other-loaded.txt'), 'File selection does not load unrelated definition files.');
$plan = jsonDocument($root . '/plan.json');
checkSame('targeted', $plan['scope']['selection'] ?? null, 'A positional file target is reported as targeted.');
checkSame(true, $plan['scope']['inventoryRestricted'] ?? null, 'A positional file target restricts the inventory.');
checkSame(8, count($plan['tests']), 'The target file contains the expected definitions.');

foreach ($plan['tests'] as $test) {
    check(str_starts_with($test['id'], $target . '::'), 'A file target keeps logical identities unchanged.');
    checkSame($target, $test['file'], 'The logical file stays project-relative.');
    check(isset($test['line'], $test['declarationLocation'], $test['callbackLocation']), 'The plan exposes source locations.');
    checkSame($target, $test['declarationLocation']['file'] ?? null, 'Inline declarations use the logical project file.');
}

$byId = [];

foreach ($plan['tests'] as $test) {
    $byId[$test['id']] = $test;
}

$inline = $byId[$target . '::inline multiline'];
checkSame($inlineDeclaration, $inline['line'], 'The declaration line is recorded.');
checkSame($inlineDeclaration, $inline['callbackLocation']['startLine'], 'The multiline callback start line is recorded.');
check($inline['callbackLocation']['endLine'] > $inline['callbackLocation']['startLine'], 'The multiline callback end line is recorded.');
$arrow = $byId[$target . '::arrow passes'];
checkSame($arrowLine, $arrow['callbackLocation']['startLine'], 'An arrow function callback location is recorded.');
$shared = $byId[$target . '::shared callback'];
checkSame($target, $shared['declarationLocation']['file'], 'A reusable callback keeps its declaration location distinct.');
checkSame('tests/Addressing/shared-callback.php', $shared['callbackLocation']['file'], 'A reusable callback exposes its own source file.');
$dataset = $byId[$target . '::dataset cases'];
checkSame(
    [$target . '::dataset cases::#1', $target . '::dataset cases::named'],
    $dataset['caseIds'],
    'Anonymous and named dataset case identities remain stable.',
);

// A targeted plan still performs no resource acquisition.
$result = cli($root, ['tests/Addressing/ResourceTarget.test.php', '--plan']);
checkSame(0, $result['exit'], 'A targeted resource plan succeeds.');
check(!is_file($root . '/tests/acquired.txt'), 'Targeted planning does not acquire resources.');

// Executing a file resolves the inherited composition and writes normal reports.
$result = cli($root, [$target, '--json=run.json', '--junit=run.xml', '--no-failed-history']);
checkSame(0, $result['exit'], 'A positional file target executes successfully.');
check(!is_file($root . '/tests/Addressing/other-loaded.txt'), 'File execution still does not load unrelated definitions.');
check(is_file($root . '/run.xml'), 'A targeted run writes a JUnit report.');
$run = jsonDocument($root . '/run.json');
checkSame(9, $run['totals']['passed'] ?? null, 'A file target executes all dataset cases.');
checkSame('targeted', $run['scope']['selection'] ?? null, 'The execution report keeps the targeted scope.');
checkSame($target, $run['tests'][0]['definitionLocation']['file'] ?? null, 'The execution report exposes project-relative definition locations.');
checkSame($target, $run['tests'][0]['callbackLocation']['file'] ?? null, 'The execution report exposes project-relative callback locations.');

$result = cli($root, ['tests/Addressing/ResourceTarget.test.php', '--no-failed-history']);
checkSame(0, $result['exit'], 'A targeted file uses the inherited resource composition.');
check(is_file($root . '/tests/acquired.txt'), 'A real targeted run acquires the composed resource.');
unlink($root . '/tests/acquired.txt');

// Declaration and callback-body lines select exactly one definition.
foreach ([$inlineDeclaration, $inlineBody] as $line) {
    $result = cli($root, [$target . ':' . $line, '--plan', '--json=line.json']);
    checkSame(0, $result['exit'], 'A declaration or callback body line plans successfully.');
    $linePlan = jsonDocument($root . '/line.json');
    checkSame(1, count($linePlan['tests']), 'A source line selects one definition.');
    checkSame($target . '::inline multiline', $linePlan['tests'][0]['id'], 'A source line selects the inline definition.');
}

$result = cli($root, [$target . ':' . $arrowLine, '--plan', '--json=line.json']);
checkSame(0, $result['exit'], 'An arrow function line plans successfully.');
checkSame($target . '::arrow passes', jsonDocument($root . '/line.json')['tests'][0]['id'], 'An arrow function line selects its definition.');

$result = cli($root, [$target . ':' . $sharedDeclaration, '--plan', '--json=line.json']);
checkSame(0, $result['exit'], 'A reusable callback declaration line plans successfully.');
checkSame($target . '::shared callback', jsonDocument($root . '/line.json')['tests'][0]['id'], 'A declaration line selects a test whose callback lives elsewhere.');

foreach ([$datasetDeclaration, $datasetBody] as $line) {
    $result = cli($root, [$target . ':' . $line, '--plan', '--json=line.json']);
    checkSame(0, $result['exit'], 'A dataset definition line plans successfully.');
    $linePlan = jsonDocument($root . '/line.json');
    checkSame(2, $linePlan['tests'][0]['cases'] ?? null, 'Line selection executes all dataset cases.');
}

$result = cli($root, [$target . ':1', '--plan']);
checkSame(2, $result['exit'], 'A location outside definitions is rejected.');
checkContains('No test definition is declared', $result['stderr'], 'A missing location is explicit.');

$ambiguousLine = lineOf($root . '/tests/Addressing/AmbiguousLine.test.php', 'same line one');
$result = cli($root, ['tests/Addressing/AmbiguousLine.test.php:' . $ambiguousLine, '--plan']);
checkSame(2, $result['exit'], 'An ambiguous location is rejected.');
checkContains('Ambiguous source location', $result['stderr'], 'An ambiguous location diagnostic is explicit.');

// Exact identities select definitions and cases literally, never by regex or substring.
$result = cli($root, ['--id=' . $target . '::dataset cases', '--plan', '--json=id.json']);
checkSame(0, $result['exit'], 'An exact definition identity plans successfully.');
$idPlan = jsonDocument($root . '/id.json');
checkSame(2, $idPlan['tests'][0]['cases'] ?? null, 'An exact definition identity selects all dataset cases.');

foreach (['#1', 'named'] as $caseName) {
    $result = cli($root, ['--id=' . $target . '::dataset cases::' . $caseName, '--plan', '--json=id.json']);
    checkSame(0, $result['exit'], 'An exact case identity plans successfully.');
    $idPlan = jsonDocument($root . '/id.json');
    checkSame([$target . '::dataset cases::' . $caseName], $idPlan['tests'][0]['caseIds'], 'An exact case identity selects one case.');
}

$result = cli($root, ['--id=' . $target . '::exact alpha', '--plan', '--json=id.json']);
checkSame(0, $result['exit'], 'An exact identity with a longer sibling succeeds.');
$idPlan = jsonDocument($root . '/id.json');
checkSame(1, count($idPlan['tests']), 'Exact identity selection does not use substring matching.');
checkSame($target . '::exact alpha', $idPlan['tests'][0]['id'], 'The exact sibling is selected.');

$result = cli($root, ['--id=' . $target . '::regex (one)', '--plan', '--json=id.json']);
checkSame(0, $result['exit'], 'An exact identity containing regex punctuation succeeds.');
checkSame($target . '::regex (one)', jsonDocument($root . '/id.json')['tests'][0]['id'], 'Regex punctuation is literal in --id.');

$result = cli($root, ['--id=' . $target . '::missing', '--plan']);
checkSame(2, $result['exit'], 'An unknown exact identity is rejected.');
checkContains('Unknown exact test or case identity', $result['stderr'], 'An unknown identity diagnostic is explicit.');

$result = cli($root, ['--id=tests/Addressing/IdentityCollision.test.php::shared::child', '--plan']);
checkSame(2, $result['exit'], 'An ambiguous exact identity is rejected.');
checkContains('Ambiguous exact identity', $result['stderr'], 'An ambiguous identity diagnostic is explicit.');

$result = cli($root, ['--id=missing-identity', '--plan']);
checkSame(2, $result['exit'], 'An identity without a file separator is rejected.');

// Sequential and parallel targeted execution expose the same logical results and locations.
$result = cli($root, [$target, '--workers=1', '--json=sequential.json', '--no-failed-history']);
checkSame(0, $result['exit'], 'A targeted sequential run succeeds.');
$result = cli($root, [$target, '--workers=2', '--json=parallel.json', '--no-failed-history']);
checkSame(0, $result['exit'], 'A targeted parallel run succeeds.');
$sequential = jsonDocument($root . '/sequential.json');
$parallel = jsonDocument($root . '/parallel.json');
$selectResult = static fn (array $case): array => [
    $case['id'],
    $case['status'],
    $case['definitionLocation'],
    $case['callbackLocation'],
];
checkSame(
    array_map($selectResult, $sequential['tests']),
    array_map($selectResult, $parallel['tests']),
    'Sequential and parallel targeted results expose the same identities, statuses and source locations.',
);

// Moving a definition changes navigation metadata, not its logical identity.
$result = cli($root, ['tests/Addressing/Moving.test.php', '--plan', '--json=moving-before.json']);
checkSame(0, $result['exit'], 'The initial moving fixture plans successfully.');
$before = jsonDocument($root . '/moving-before.json')['tests'][0];
put($root, 'tests/Addressing/Moving.test.php', str_replace('return test(', "\n\n\nreturn test(", $initialMoving));
$result = cli($root, ['tests/Addressing/Moving.test.php', '--plan', '--json=moving-after.json']);
checkSame(0, $result['exit'], 'The moved fixture plans successfully.');
$after = jsonDocument($root . '/moving-after.json')['tests'][0];
checkSame($before['id'], $after['id'], 'Moving a definition does not change its logical identity.');
check($after['line'] > $before['line'], 'Moving a definition updates its navigation line.');

// Exact identities preserve whitespace and can be round-tripped from a JSON plan.
$whitespaceFile = 'tests/Addressing/WhitespaceTarget.test.php';
$result = cli($root, ['--id=' . $whitespaceFile . ':: spaced identity ', '--plan', '--json=whitespace-plan.json']);
checkSame(0, $result['exit'], 'An exact identity with significant whitespace plans successfully.');
$whitespacePlan = jsonDocument($root . '/whitespace-plan.json');
$whitespaceId = $whitespacePlan['tests'][0]['id'];
checkSame($whitespaceFile . ':: spaced identity ', $whitespaceId, 'The plan preserves significant whitespace in identities.');
$result = cli($root, ['--id=' . $whitespaceId, '--json=whitespace-run.json', '--no-failed-history']);
checkSame(0, $result['exit'], 'A whitespace identity round-tripped from JSON executes successfully.');
checkSame(1, jsonDocument($root . '/whitespace-run.json')['totals']['passed'] ?? null, 'The whitespace identity selects one case.');

// Collision validation stays consistent between supervisor planning and worker reconstruction.
$collisionFiles = [
    'tests/Addressing/CollisionDatasetFirst.test.php',
    'tests/Addressing/CollisionDefinitionFirst.test.php',
];

foreach ($collisionFiles as $collisionFile) {
    $result = cli($root, ['--id=' . $collisionFile . '::shared::child', '--no-failed-history']);
    checkSame(2, $result['exit'], 'An ambiguous colliding exact identity is rejected in both declaration orders.');
    checkContains('Ambiguous exact identity', $result['stderr'], 'The collision ambiguity diagnostic is explicit.');
}

$datasetFirstFile = 'tests/Addressing/CollisionDatasetFirst.test.php';
$datasetFirstTargetLine = lineOf($root . '/' . $datasetFirstFile, "test('shared::child'");
foreach (['1', '2'] as $workers) {
    $result = cli($root, [$datasetFirstFile . ':' . $datasetFirstTargetLine, '--workers=' . $workers, '--no-failed-history']);
    checkSame(1, $result['exit'], 'A colliding later definition remains a planning error with workers=' . $workers . '.');
    checkContains('PLAN    ' . $datasetFirstFile . '::shared::child', $result['stdout'], 'The colliding definition is the planning error.');
}

$definitionFirstFile = 'tests/Addressing/CollisionDefinitionFirst.test.php';
$definitionFirstDatasetLine = lineOf($root . '/' . $definitionFirstFile, "test('shared',");
foreach (['1', '2'] as $workers) {
    $result = cli($root, [$definitionFirstFile . ':' . $definitionFirstDatasetLine, '--workers=' . $workers, '--no-failed-history']);
    checkSame(1, $result['exit'], 'A colliding later dataset definition remains a planning error with workers=' . $workers . '.');
    checkContains('PLAN    ' . $definitionFirstFile . '::shared', $result['stdout'], 'The colliding dataset definition is the planning error.');
}

$definitionFirstPassingLine = lineOf($root . '/' . $definitionFirstFile, "test('shared::child'");
$result = cli($root, [$definitionFirstFile . ':' . $definitionFirstPassingLine, '--workers=1', '--json=collision-sequential.json', '--no-failed-history']);
checkSame(0, $result['exit'], 'The non-colliding side of a reversed declaration executes sequentially.');
$result = cli($root, [$definitionFirstFile . ':' . $definitionFirstPassingLine, '--workers=2', '--json=collision-parallel.json', '--no-failed-history']);
checkSame(0, $result['exit'], 'The non-colliding side of a reversed declaration executes in parallel.');
$selectCollisionResult = static fn (array $case): array => [
    $case['id'],
    $case['status'],
    $case['definitionLocation'],
    $case['callbackLocation'],
];
checkSame(
    array_map($selectCollisionResult, jsonDocument($root . '/collision-sequential.json')['tests']),
    array_map($selectCollisionResult, jsonDocument($root . '/collision-parallel.json')['tests']),
    'Sequential and parallel collision-targeted runs reconstruct the same definition.',
);
checkSame(
    $definitionFirstFile . '::shared::child',
    jsonDocument($root . '/collision-parallel.json')['tests'][0]['id'],
    'The worker executes the targeted definition, not a case that merely shares its final id.',
);

// Lexical target paths are canonicalized before resource lookup, while filesystem aliases still resolve source lines.
$result = cli($root, ['tests/Decoy/../Addressing/Target.test.php:' . $inlineDeclaration, '--plan', '--json=canonical-target.json']);
checkSame(0, $result['exit'], 'A lexical parent segment in a positional target is canonicalized.');
check(!is_file($root . '/tests/Decoy/decoy-loaded.txt'), 'A canonicalized target does not load an unrelated composition.');
checkSame(
    '//server/share/tests/A.test.php',
    \Kaly\Tests\Definition\TestSource::canonicalPath('//server/share/../share/tests/A.test.php'),
    'UNC path canonicalization keeps the server prefix.',
);
checkSame(
    '../outside/A.test.php',
    \Kaly\Tests\Definition\TestSource::canonicalPath('../outside/A.test.php'),
    'Relative parent segments that escape the workspace are preserved.',
);

if (PHP_OS_FAMILY !== 'Windows') {
    check(symlink('Target.test.php', $root . '/tests/Addressing/Alias.test.php'), 'The alias fixture symlink is created.');
    $result = cli($root, ['tests/Addressing/Alias.test.php:' . $inlineDeclaration, '--plan', '--json=alias.json']);
    checkSame(0, $result['exit'], 'A symlinked positional target still resolves its declaration line.');
    checkSame(1, count(jsonDocument($root . '/alias.json')['tests']), 'A symlinked positional target selects one definition.');
}

// Windows separators are normalized, and a drive letter is not mistaken for a line separator.
$result = cli($root, ['tests\\Addressing\\Target.test.php:' . $inlineDeclaration, '--plan', '--json=windows.json']);
checkSame(0, $result['exit'], 'Windows relative separators are accepted.');
checkSame($target . '::inline multiline', jsonDocument($root . '/windows.json')['tests'][0]['id'], 'Windows separators resolve the same definition.');
$result = cli($root, ['C:\\missing\\tests\\Target.test.php:42', '--plan']);
checkSame(2, $result['exit'], 'A missing Windows drive path is rejected.');
checkContains('Targeted test file not found', $result['stderr'], 'A Windows drive letter does not become a line separator.');

// Invalid paths and conflicting selection modes are explicit.
foreach ([
    ['tests/Addressing/Missing.test.php'],
    ['tests/Addressing/shared-callback.php'],
    ['other/Outside.test.php'],
    [$target, '--tests=tests'],
    [$target, '--changed'],
    [$target, '--filter=inline'],
    [$target, '--without=database'],
    [$target, '--id=' . $target . '::inline multiline'],
    [$target, 'tests/Addressing/Moving.test.php'],
    ['--id=' . $target . '::inline multiline', '--filter=inline'],
] as $arguments) {
    $result = cli($root, $arguments);
    checkSame(2, $result['exit'], 'Invalid or conflicting target arguments are rejected: ' . implode(' ', $arguments));
}

// Failure history is preserved by restricted runs, including incomplete markers.
$result = cli($root, []);
checkSame(1, $result['exit'], 'The fixture full run contains the expected failure.');
$historyPath = $root . '/.kaly-tests/failed.json';
check(is_file($historyPath), 'The fixture full run writes failure history.');
$history = jsonDocument($historyPath);
$failingId = 'tests/Addressing/Failing.test.php::failing case';
check(in_array($failingId, $history['failed'], true), 'The full run records the failing case.');
$history['failed'][] = 'tests/Missing.test.php::gone';
$history['marker'] = ['runId' => 'contract-incomplete', 'reasons' => ['missing_results'], 'at' => gmdate('c')];
$history['generation'] = (int) ($history['generation'] ?? 0) + 1;
file_put_contents($historyPath, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

$passFailFile = 'tests/Addressing/HistoryPassFail.test.php';
$passFailPassingId = $passFailFile . '::history passing';
$passFailFailingId = $passFailFile . '::history failing';
$passFailPassingLine = lineOf($root . '/' . $passFailFile, "test('history passing'");
check(in_array($passFailFailingId, $history['failed'], true), 'The full run records a failure beside a passing definition.');

$result = cli($root, [$passFailFile . ':' . $passFailPassingLine]);
checkSame(0, $result['exit'], 'Line targeting one passing definition executes successfully.');
$history = jsonDocument($historyPath);
check(in_array($passFailFailingId, $history['failed'], true), 'Line targeting does not prune another definition failure in the same file.');

$result = cli($root, ['--id=' . $passFailPassingId]);
checkSame(0, $result['exit'], 'Exact-ID targeting one passing definition executes successfully.');
$history = jsonDocument($historyPath);
check(in_array($passFailFailingId, $history['failed'], true), 'Exact-ID targeting does not prune another definition failure in the same file.');

$historyBeforeInvalid = (string) file_get_contents($historyPath);
$result = cli($root, ['--id=' . $passFailPassingId . '::missing']);
checkSame(2, $result['exit'], 'An unknown dataset identity remains an invalid invocation.');
checkSame($historyBeforeInvalid, (string) file_get_contents($historyPath), 'An invalid exact-identity invocation does not rewrite failure history.');

$planningFile = 'tests/Addressing/HistoryPlanning.test.php';
$planningPassingId = $planningFile . '::planning passing';
$planningBrokenId = $planningFile . '::planning broken';
$planningPassingLine = lineOf($root . '/' . $planningFile, "test('planning passing'");
$history = jsonDocument($historyPath);
check(in_array($planningBrokenId, $history['planning'], true), 'The full run records the retained planning error.');

$result = cli($root, [$planningFile . ':' . $planningPassingLine]);
checkSame(0, $result['exit'], 'Line targeting a valid definition is not blocked by an unrelated planning error.');
$history = jsonDocument($historyPath);
check(in_array($planningBrokenId, $history['planning'], true), 'Line targeting does not prune another definition planning error in the same file.');

$result = cli($root, ['--id=' . $planningPassingId]);
checkSame(0, $result['exit'], 'Exact-ID targeting a valid definition is not blocked by an unrelated planning error.');
$history = jsonDocument($historyPath);
check(in_array($planningBrokenId, $history['planning'], true), 'Exact-ID targeting does not prune another definition planning error in the same file.');

$result = cli($root, ['tests/Addressing/Moving.test.php']);
checkSame(0, $result['exit'], 'A restricted targeted run succeeds.');
$history = jsonDocument($historyPath);
check(in_array($failingId, $history['failed'], true), 'A restricted run preserves unrelated failure entries.');
check(in_array('tests/Missing.test.php::gone', $history['failed'], true), 'A restricted run does not prune missing unrelated files.');
checkSame('contract-incomplete', $history['marker']['runId'] ?? null, 'A restricted run never clears an incomplete marker.');

echo 'Addressability contract harness passed (' . HarnessState::$checks . " checks).\n";
