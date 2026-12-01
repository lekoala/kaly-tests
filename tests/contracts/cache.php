<?php

declare(strict_types=1);

/**
 * Independent contract harness for the explicit success-cache spike.
 *
 * Uses CLI black-box scenarios and explicit checks; the runner is never used
 * to judge its own cache behavior.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if ($expectedAssertions !== false && (string) ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: zend.assertions mismatch in cache harness.' . "\n");
    exit(1);
}

echo 'Cache contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

final class CacheHarnessState
{
    public static int $checks = 0;

    /** @var list<string> */
    public static array $directories = [];
}

function check(bool $condition, string $message): void
{
    CacheHarnessState::$checks++;

    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
}

function checkSame(mixed $expected, mixed $actual, string $message): void
{
    CacheHarnessState::$checks++;

    if ($expected !== $actual) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n"
            . '  expected: ' . var_export($expected, true) . "\n"
            . '  actual:   ' . var_export($actual, true) . "\n");
        exit(1);
    }
}

function makeTempDir(string $prefix): string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . '-' . bin2hex(random_bytes(6));

    if (!mkdir($dir, 0o777, true) && !is_dir($dir)) {
        fwrite(STDERR, 'FAIL: Cannot create temp dir.' . "\n");
        exit(1);
    }

    CacheHarnessState::$directories[] = $dir;

    return $dir;
}

function removeTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }

        $path = $item->getPathname();

        if ($item->isDir()) {
            rmdir($path);
        } else {
            unlink($path);
        }
    }

    rmdir($dir);
}

register_shutdown_function(static function (): void {
    foreach (CacheHarnessState::$directories as $directory) {
        removeTree($directory);
    }
});

function putFile(string $root, string $relative, string $contents): void
{
    $path = $root . '/' . ltrim($relative, '/');
    $directory = dirname($path);

    if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
        fwrite(STDERR, 'FAIL: Cannot create fixture directory.' . "\n");
        exit(1);
    }

    file_put_contents($path, $contents);
}

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string} */
function runCli(string $cwd, array $args, array $phpArgs = []): array
{
    $bin = dirname(__DIR__, 2) . '/bin/kaly-tests';
    $command = array_merge([PHP_BINARY], $phpArgs, [$bin], $args);
    $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-cache-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-cache-err-');

    if ($stdoutFile === false || $stderrFile === false) {
        fwrite(STDERR, 'FAIL: Cannot create CLI capture files.' . "\n");
        exit(1);
    }

    $pipes = [];
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
        $pipes,
        $cwd,
    );

    if (!is_resource($process)) {
        fwrite(STDERR, 'FAIL: Cannot launch kaly-tests.' . "\n");
        exit(1);
    }

    fclose($pipes[0]);
    $exit = proc_close($process);
    $stdout = (string) file_get_contents($stdoutFile);
    $stderr = (string) file_get_contents($stderrFile);
    unlink($stdoutFile);
    unlink($stderrFile);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string, json: array<array-key, mixed>} */
function runJson(string $cwd, array $args, array $phpArgs = []): array
{
    $report = $cwd . '/run-report.json';

    if (is_file($report)) {
        unlink($report);
    }

    $result = runCli($cwd, array_merge($args, ['--json=run-report.json']), $phpArgs);
    $contents = is_file($report) ? file_get_contents($report) : false;
    $decoded = $contents === false ? [] : json_decode($contents, true);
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

function bootstrapCode(): string
{
    return <<<'PHP'
<?php
declare(strict_types=1);

$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);
PHP;
}

function makeProject(string $testCode, ?string $subject = null, bool $withResources = false): string
{
    $root = makeTempDir('kaly-cache-contract-');
    putFile($root, 'bootstrap.php', bootstrapCode());
    putFile($root, 'src/Subject.php', $subject ?? subjectCode());
    putFile($root, 'src/Holder.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace CacheFixture;

final class Holder
{
}
PHP);
    putFile($root, 'tests/cache.test.php', "<?php\ndeclare(strict_types=1);\n\n" . $testCode . "\n");

    if ($withResources) {
        putFile($root, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

return \Kaly\Tests\Resource\ResourceDefinitions::create()
    ->factory(\CacheFixture\Holder::class, static fn (): \CacheFixture\Holder => new \CacheFixture\Holder());
PHP);
    }

    return $root;
}

/** @return list<string> */
function cacheFiles(string $root): array
{
    $directory = $root . '/.kaly-tests/success-cache';

    if (!is_dir($directory)) {
        return [];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY,
    );

    foreach ($iterator as $item) {
        if ($item instanceof SplFileInfo && $item->isFile() && str_ends_with($item->getFilename(), '.json')) {
            $files[] = $item->getPathname();
        }
    }

    sort($files);

    return $files;
}

// A cacheable success is written only with --cache and reused on the next run.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('pure value', function (): void {
        usleep(1000);
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);

$default = runCli($root, ['--bootstrap=bootstrap.php']);
checkSame(0, $default['exit'], 'Default run passes.');
check(str_contains($default['stdout'], 'PASSED'), 'Default run executes the test.');
check(!str_contains($default['stdout'], 'Cache:'), 'Default run has no cache report.');
checkSame([], cacheFiles($root), 'Default behavior does not write success cache entries.');

$first = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $first['exit'], 'First cache run passes.');
checkSame(0, $first['json']['cache']['hits'] ?? null, 'First cache run has no hit.');
checkSame(1, $first['json']['cache']['writes'] ?? null, 'First cache run writes one success.');
checkSame(1, count(cacheFiles($root)), 'One immutable cache entry exists.');
checkSame(1, $first['json']['tests'][0]['assertions'] ?? null, 'Executed assertions are counted.');

$second = runJson($root, ['--bootstrap=bootstrap.php', '--cache', '--junit=cache-report.xml']);
checkSame(0, $second['exit'], 'Second cache run passes.');
check(str_contains($second['stdout'], 'CACHED'), 'Cache reuse is explicit in the text report.');
checkSame(1, $second['json']['cache']['hits'] ?? null, 'Second cache run hits once.');
checkSame(0, $second['json']['tests'][0]['assertions'] ?? null, 'Historical assertions are not counted as current assertions.');
checkSame('hit', $second['json']['tests'][0]['cacheStatus'] ?? null, 'The case carries an explicit cache status.');
checkSame(1, $second['json']['tests'][0]['cachedAssertions'] ?? null, 'Historical assertions remain separate metadata.');
check((float) ($second['json']['tests'][0]['durationMs'] ?? -1) === 0.0, 'Historical duration is not reused as current duration.');
check(str_contains((string) file_get_contents($root . '/cache-report.xml'), '<system-out>cache hit</system-out>'), 'JUnit marks a reused success explicitly.');

$uncached = runCli($root, ['--bootstrap=bootstrap.php']);
check(str_contains($uncached['stdout'], 'PASSED'), 'A run without --cache executes even when an entry exists.');
check(!str_contains($uncached['stdout'], 'CACHED'), 'A run without --cache never reports reuse.');

// Empty cacheable() declares no external class dependency and still uses the test file/environment inputs.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('empty dependency declaration', function (): void {
        \Kaly\Tests\expect(40 + 2)->toBe(42);
    })->cacheable(),
];
PHP);
runJson($root, ['--cache']);
$emptyHit = runJson($root, ['--cache']);
checkSame(1, $emptyHit['json']['cache']['hits'] ?? null, 'An empty dependency declaration is explicit and reusable.');

// Class content invalidates the entry.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('class input', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);
runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
putFile($root, 'src/Subject.php', subjectCode(42, 'changed'));
$changed = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $changed['json']['cache']['hits'] ?? null, 'A changed class file is not reused.');
checkSame(1, $changed['json']['cache']['misses'] ?? null, 'A changed class file executes as a miss.');

// Refresh ignores an existing hit and renews it.
$refresh = runJson($root, ['--bootstrap=bootstrap.php', '--refresh-cache']);
checkSame(0, $refresh['json']['cache']['hits'] ?? null, '--refresh-cache does not reuse entries.');
checkSame(1, $refresh['json']['cache']['forced'] ?? null, '--refresh-cache forces execution.');
check(str_contains($refresh['stdout'], 'PASSED'), '--refresh-cache really executes the case.');
$afterRefresh = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, $afterRefresh['json']['cache']['hits'] ?? null, 'A refreshed entry can be reused.');

// findFile() must not include the class file: the hit adds no loader side effect.
$root = makeTempDir('kaly-cache-autoload-');
putFile($root, 'bootstrap.php', bootstrapCode());
putFile($root, 'src/Subject.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace CacheFixture;

file_put_contents(__DIR__ . '/../loads.txt', 'x', FILE_APPEND);

final class Subject
{
    public static function value(): int
    {
        return 42;
    }
}
PHP);
putFile($root, 'tests/cache.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('no autoload', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);
runCli($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, is_file($root . '/loads.txt') ? strlen((string) file_get_contents($root . '/loads.txt')) : 0, 'First execution loads the class once.');
runCli($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, strlen((string) file_get_contents($root . '/loads.txt')), 'Cache lookup and reuse never include the class file.');

// A class preloaded from a different file than Composer resolves is not cacheable.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('preloaded dependency conflict', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);
putFile($root, 'src/Preloaded.php', subjectCode(42, 'preloaded'));
putFile($root, 'bootstrap.php', <<<'PHP'
<?php
declare(strict_types=1);
$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);
require __DIR__ . '/src/Preloaded.php';
PHP);
$preloaded = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $preloaded['exit'], 'A preloaded dependency conflict still executes.');
checkSame(1, $preloaded['json']['cache']['ineligible'] ?? null, 'A dependency loaded from another file is ineligible.');
checkSame(0, count(cacheFiles($root)), 'No entry is written for a conflicting preloaded dependency.');

// Dataset scalar/array identity preserves types and order.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('dataset identity', function (mixed $value): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })
        ->with([1], ['1'], [[1, 2]], [[2, 1]])
        ->cacheable(\CacheFixture\Subject::class),
];
PHP);
$dataset = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(4, $dataset['json']['cache']['writes'] ?? null, 'Four typed dataset cases are written.');
checkSame(4, count(cacheFiles($root)), 'Int/string and array order produce distinct keys.');
$entries = cacheFiles($root);
unlink($entries[0]);
$mixed = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $mixed['exit'], 'A mixed cache run passes.');
checkSame(3, $mixed['json']['cache']['hits'] ?? null, 'The remaining dataset entries still hit.');
checkSame(1, $mixed['json']['cache']['misses'] ?? null, 'One missing dataset entry leaves one executed case.');
checkSame(3, count(array_filter($mixed['json']['tests'], static fn (array $case): bool => $case['cacheStatus'] === 'hit')), 'Mixed results keep cache provenance per case.');

// Float dataset identity is exact even when serialize_precision rounds values.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('float identity', function (float $value): void {
        \Kaly\Tests\expect($value)->toBeGreaterThan(0.0);
    })->with([1.11], [1.12])->cacheable(\CacheFixture\Subject::class),
];
PHP);
$floats = runJson($root, ['--bootstrap=bootstrap.php', '--cache'], ['-d', 'serialize_precision=1']);
checkSame(2, $floats['json']['cache']['writes'] ?? null, 'Rounded-but-distinct floats produce distinct entries.');
checkSame(2, count(cacheFiles($root)), 'Rounded float datasets do not share a cache file.');

// Large array datasets are hashed as a stream rather than materializing another tree.
$root = makeProject(<<<'PHP'
$values = range(1, 150000);

return [
    \Kaly\Tests\test('large array identity', function (array $values): void {
        \Kaly\Tests\expect(count($values))->toBe(150000);
    })->with([$values])->cacheable(\CacheFixture\Subject::class),
];
PHP);
$largeDataset = runJson($root, ['--bootstrap=bootstrap.php', '--cache'], ['-d', 'memory_limit=128M']);
checkSame(0, $largeDataset['exit'], 'A large scalar array dataset fits in memory while fingerprinting.');
checkSame(1, $largeDataset['json']['cache']['writes'] ?? null, 'A large scalar array dataset can be cached.');

// A large string before a non-scalar value is streamed without being copied.
$root = makeProject(<<<'PHP'
$payload = str_repeat('x', 64 * 1024 * 1024);

return [
    \Kaly\Tests\test('large string before object', function (array $value): void {
        \Kaly\Tests\expect(strlen($value['payload']))->toBe(64 * 1024 * 1024);
    })->with([['payload' => $payload, 'invalid' => (object) ['bad' => true]]])->cacheable(\CacheFixture\Subject::class),
];
PHP);
$largeString = runJson($root, ['--bootstrap=bootstrap.php', '--cache'], ['-d', 'memory_limit=128M']);
checkSame(0, $largeString['exit'], 'A large string before an object does not abort the run.');
checkSame(1, $largeString['json']['cache']['ineligible'] ?? null, 'The object still makes the dataset ineligible.');

// Non-scalar datasets, injected resources, runtime contexts and unresolved declarations stay uncacheable.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('object dataset', function (mixed $value): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->with([(object) ['value' => 1]])->cacheable(\CacheFixture\Subject::class),
    \Kaly\Tests\test('runtime context', function (\Kaly\Tests\Resource\RunContext $context): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->cacheable(\CacheFixture\Subject::class),
    \Kaly\Tests\test('worker context', function (\Kaly\Tests\Resource\WorkerContext $context): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->cacheable(\CacheFixture\Subject::class),
    \Kaly\Tests\test('missing dependency', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->cacheable(\CacheFixture\Missing::class),
];
PHP);
$ineligible = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $ineligible['exit'], 'Ineligible cache declarations still execute normally.');
checkSame(4, $ineligible['json']['cache']['ineligible'] ?? null, 'Four declared cases are ineligible.');
checkSame(0, $ineligible['json']['cache']['writes'] ?? null, 'Ineligible cases are not written.');
$ineligibleAgain = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $ineligibleAgain['json']['cache']['hits'] ?? null, 'Ineligible cases never hit.');

$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('injected resource', function (\CacheFixture\Holder $holder): void {
        \Kaly\Tests\expect($holder)->toBeInstanceOf(\CacheFixture\Holder::class);
    })->cacheable(\CacheFixture\Subject::class),
];
PHP, null, true);
$resource = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $resource['exit'], 'A resource-injected cacheable declaration executes.');
checkSame(1, $resource['json']['cache']['ineligible'] ?? null, 'Injected resources exclude caching.');
checkSame(0, count(cacheFiles($root)), 'No entry is written for a resource-injected case.');

// Test file content invalidates the entry even when behavior is unchanged.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('test file input', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);
runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
file_put_contents($root . '/tests/cache.test.php', "\n// changed\n", FILE_APPEND);
$testChanged = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $testChanged['json']['cache']['hits'] ?? null, 'A changed test file is not reused.');
checkSame(1, $testChanged['json']['cache']['misses'] ?? null, 'A changed test file executes as a miss.');

// Bootstrap and resources files are fingerprint inputs even when no resource is injected.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('input invalidation', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->cacheable(\CacheFixture\Subject::class),
];
PHP, null, true);
runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
file_put_contents($root . '/bootstrap.php', "\n// changed\n", FILE_APPEND);
$bootstrapChanged = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $bootstrapChanged['json']['cache']['hits'] ?? null, 'A changed bootstrap invalidates the cache.');
file_put_contents($root . '/tests/resources.php', "\n// changed\n", FILE_APPEND);
$resourcesChanged = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $resourcesChanged['json']['cache']['hits'] ?? null, 'A changed resources file invalidates the cache.');

// A corrupt entry is a miss and is replaced by a fresh success.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('corruption', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);
runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
$files = cacheFiles($root);
checkSame(1, count($files), 'One cache file exists before corruption.');
file_put_contents($files[0], '{not json');
$corrupt = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, $corrupt['json']['cache']['corrupt'] ?? null, 'Corruption is counted explicitly.');
checkSame(1, $corrupt['json']['cache']['misses'] ?? null, 'Corruption is treated as a miss.');
checkSame(1, $corrupt['json']['cache']['writes'] ?? null, 'A corrupt entry is renewed after execution.');

// Skips and risky cases are not successes and are never written.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('declarative skip', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->skip('contract')->cacheable(\CacheFixture\Subject::class),
    \Kaly\Tests\test('risky case', function (): void {
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);
$nonSuccess = runJson($root, ['--bootstrap=bootstrap.php', '--cache', '--allow-risky']);
checkSame(0, $nonSuccess['exit'], 'Skipped and allowed risky cases do not fail the run.');
checkSame(0, $nonSuccess['json']['cache']['writes'] ?? null, 'Skipped and risky cases are not written.');
$nonSuccessAgain = runJson($root, ['--bootstrap=bootstrap.php', '--cache', '--allow-risky']);
checkSame(0, $nonSuccessAgain['json']['cache']['hits'] ?? null, 'Skipped and risky cases never hit.');

// Inputs changing during execution prevent the success from being recorded.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('mutates input', function (): void {
        file_put_contents(__DIR__ . '/../bootstrap.php', "// mutated\n", FILE_APPEND);
        \Kaly\Tests\expect(true)->toBeTrue();
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);
$mutating = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, $mutating['json']['cache']['unstable'] ?? null, 'A changed input is detected after execution.');
checkSame(0, $mutating['json']['cache']['writes'] ?? null, 'An unstable success is not recorded.');
$mutatingAgain = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, $mutatingAgain['json']['cache']['unstable'] ?? null, 'Every mutating run remains unstable.');
checkSame(0, $mutatingAgain['json']['cache']['hits'] ?? null, 'An unstable success never becomes a hit.');

// A previous failure is really re-executed even when reverting to an already cached fingerprint.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('previous failure', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);
runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
putFile($root, 'src/Subject.php', subjectCode(41, 'failing'));
$failure = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, $failure['exit'], 'The changed implementation fails.');
checkSame(1, count(cacheFiles($root)), 'A failing execution does not add a success entry.');
putFile($root, 'src/Subject.php', subjectCode(42));
$reverted = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $reverted['exit'], 'The reverted implementation passes again.');
check(str_contains($reverted['stdout'], 'PASSED'), 'A previous failure is re-executed rather than reused.');
checkSame(1, $reverted['json']['cache']['forced'] ?? null, 'The previous failure forces execution.');
$afterFailure = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, $afterFailure['json']['cache']['hits'] ?? null, 'The re-executed success can be reused afterwards.');

// An incomplete marker disables reuse for that run, then a clean full run clears it.
putFile($root, '.kaly-tests/failed.json', json_encode([
    'version' => 2,
    'generation' => 10,
    'marker' => ['runId' => 'contract', 'reasons' => ['missing_results'], 'at' => gmdate('c')],
    'failed' => [],
    'planning' => [],
], JSON_PRETTY_PRINT) . "\n");
$incomplete = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, $incomplete['json']['cache']['forced'] ?? null, 'The incomplete marker forces execution.');
checkSame(true, $incomplete['json']['cache']['reuseDisabled'] ?? null, 'The incomplete marker is explicit in cache reporting.');
check(str_contains($incomplete['stdout'], 'PASSED'), 'The marker run really executes.');
$afterMarker = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, $afterMarker['json']['cache']['hits'] ?? null, 'Once cleared, the next run may reuse the success.');

// Parallel execution uses the same supervisor-side cache without protocol changes.
$root = makeProject(<<<'PHP'
return [
    \Kaly\Tests\test('parallel cache', function (): void {
        usleep(1000);
        \Kaly\Tests\expect(true)->toBeTrue();
    })->cacheable(\CacheFixture\Subject::class),
];
PHP);
$sequentialFirst = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(0, $sequentialFirst['exit'], 'Sequential first run passes.');
checkSame(1, $sequentialFirst['json']['cache']['writes'] ?? null, 'Sequential first run writes an entry.');
$parallelFirst = runJson($root, ['--bootstrap=bootstrap.php', '--cache', '--workers=2']);
checkSame(0, $parallelFirst['exit'], 'Parallel first run passes.');
checkSame(0, $parallelFirst['json']['cache']['hits'] ?? null, 'Parallel execution does not reuse a sequential entry.');
checkSame(1, $parallelFirst['json']['cache']['misses'] ?? null, 'Parallel execution uses an isolated cache key.');
$parallelSecond = runJson($root, ['--bootstrap=bootstrap.php', '--cache', '--workers=2']);
checkSame(0, $parallelSecond['exit'], 'Parallel cache-hit run passes.');
checkSame(1, $parallelSecond['json']['cache']['hits'] ?? null, 'Parallel run reuses through the supervisor.');
checkSame([], $parallelSecond['json']['runtimeErrors'] ?? null, 'Parallel cache reuse produces no protocol error.');
$sequentialAgain = runJson($root, ['--bootstrap=bootstrap.php', '--cache']);
checkSame(1, $sequentialAgain['json']['cache']['hits'] ?? null, 'Sequential execution keeps its own isolated entry.');

echo 'Cache contract harness completed (' . CacheHarnessState::$checks . " checks).\n";
