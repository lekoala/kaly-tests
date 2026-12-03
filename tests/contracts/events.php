<?php

declare(strict_types=1);

/**
 * Independent contract harness for public execution events and stderr progress.
 *
 * The harness is intentionally black-box: it reads the emitted NDJSON stream
 * and stderr, without using the runner implementation to validate itself.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if ($expectedAssertions !== false && (string) ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: zend.assertions mismatch in events harness.' . "\n");
    exit(1);
}

echo 'Events contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

final class EventsHarnessState
{
    public static int $checks = 0;

    /** @var list<string> */
    public static array $directories = [];
}

function check(bool $condition, string $message): void
{
    EventsHarnessState::$checks++;

    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
}

function checkSame(mixed $expected, mixed $actual, string $message): void
{
    EventsHarnessState::$checks++;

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

    EventsHarnessState::$directories[] = $dir;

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

        if ($item->isLink()) {
            unlink($path);
            continue;
        }

        if (!is_writable($path)) {
            chmod($path, 0o777);
        }

        $item->isDir() ? rmdir($path) : unlink($path);
    }

    if (!is_writable($dir)) {
        chmod($dir, 0o777);
    }

    rmdir($dir);
}

register_shutdown_function(static function (): void {
    foreach (EventsHarnessState::$directories as $directory) {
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
function runProcess(array $args, string $cwd): array
{
    $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-events-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-events-err-');
    $pipes = [];
    $process = proc_open(
        $args,
        [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
        $pipes,
        $cwd,
    );

    if (!is_resource($process)) {
        fwrite(STDERR, 'FAIL: Cannot launch process.' . "\n");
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

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string} */
function runGit(string $root, array $args): array
{
    $result = runProcess(array_merge(
        ['git', '-C', $root, '-c', 'user.name=Probe', '-c', 'user.email=probe@example.com'],
        $args,
    ), $root);

    if ($result['exit'] !== 0) {
        fwrite(STDERR, 'FAIL: git ' . implode(' ', $args) . "\n" . $result['stderr']);
        exit(1);
    }

    return $result;
}

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string} */
function runCli(string $cwd, array $args): array
{
    return runProcess(array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests'], $args), $cwd);
}

/** @return list<array<string, mixed>> */
function readEvents(string $path): array
{
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    check(is_array($lines) && $lines !== [], 'Event stream exists and is not empty: ' . $path);
    $events = [];
    $sequence = 0;
    $runId = null;

    foreach ($lines as $line) {
        $event = json_decode($line, true);
        check(is_array($event), 'Every event line is valid JSON.');
        checkSame(1, $event['schemaVersion'] ?? null, 'Every event declares schemaVersion 1.');
        check(is_string($event['runId'] ?? null) && $event['runId'] !== '', 'Every event carries a run identity.');
        $runId ??= $event['runId'];
        checkSame($runId, $event['runId'], 'All events share one run identity.');
        $sequence++;
        checkSame($sequence, $event['seq'] ?? null, 'Event sequence numbers are monotonic and contiguous.');
        check(is_string($event['event'] ?? null), 'Every event has a type.');
        check(is_int($event['elapsedMs'] ?? null) || is_float($event['elapsedMs'] ?? null), 'Every event has elapsed time.');
        check(($event['elapsedMs'] ?? -1) >= 0, 'Elapsed time is never negative.');
        $events[] = $event;
    }

    return $events;
}

/** @param list<array<string, mixed>> $events @return list<array<string, mixed>> */
function eventsOfType(array $events, string $type): array
{
    return array_values(array_filter($events, static fn (array $event): bool => ($event['event'] ?? null) === $type));
}

/** @param list<array<string, mixed>> $events @return array<string, string> */
function terminalStatuses(array $events): array
{
    $statuses = [];

    foreach (eventsOfType($events, 'case:result') as $event) {
        check(is_string($event['id'] ?? null), 'Terminal events carry logical case identity.');
        check(is_string($event['status'] ?? null), 'Terminal events carry outcome status.');
        $statuses[$event['id']] = $event['status'];
    }

    return $statuses;
}

function writeBasicFixture(string $root, bool $includeIncremental = false): void
{
    putFile($root, 'tests/basic.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('passing case', function (): void {
        expect(1)->toBe(1);
    }),
    test('failing case', function (): void {
        expect(false)->toBeTrue();
    }),
    test('error case', function (): void {
        throw new RuntimeException('deliberate error');
    }),
    test('skipped case', function (): void {})->skip('not needed'),
];
PHP_FIXTURE);
    if (!$includeIncremental) {
        return;
    }

    putFile($root, 'tests/incremental.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('slow passing case', function (): void {
        $release = dirname(__DIR__) . '/release-observation';
        $deadline = microtime(true) + 5.0;

        while (!is_file($release) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        if (is_file($release)) {
            unlink($release);
        }

        expect(1)->toBe(1);
    }),
];
PHP_FIXTURE);
}

// Incremental observation: case:start is visible long before the case result in both execution modes.
$incrementalRoot = makeTempDir('kaly-events-incremental-');
writeBasicFixture($incrementalRoot, true);

foreach ([[], ['--workers=2']] as $modeIndex => $incrementalMode) {
    $eventPath = $incrementalRoot . '/incremental-' . $modeIndex . '.ndjson';
    $stdoutFile = $incrementalRoot . '/stdout-' . $modeIndex . '.txt';
    $stderrFile = $incrementalRoot . '/stderr-' . $modeIndex . '.txt';
    $pipes = [];
    $process = proc_open(
        array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests', 'tests/incremental.test.php', '--events=' . $eventPath, '--no-failed-history'], $incrementalMode),
        [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
        $pipes,
        $incrementalRoot,
    );
    check(is_resource($process), 'Incremental CLI process starts.');
    fclose($pipes[0]);
    $observedStart = false;
    $observedEarlyResult = false;
    $deadline = microtime(true) + 5.0;

    while (microtime(true) < $deadline) {
        if (is_file($eventPath)) {
            $partial = (string) file_get_contents($eventPath);
            $observedStart = $observedStart || str_contains($partial, '"event":"case:start"');
            $observedEarlyResult = $observedEarlyResult || str_contains($partial, '"event":"case:result"');

            if ($observedStart) {
                break;
            }
        }

        usleep(20_000);
    }

    putFile($incrementalRoot, 'release-observation', 'release');
    check($observedStart, 'An external observer sees case:start while the long-running case is still executing.');
    check(!$observedEarlyResult, 'The terminal case event is not emitted before execution finishes.');
    $incrementalExit = proc_close($process);
    checkSame(0, $incrementalExit, 'The incremental target eventually completes successfully.');
    $incrementalEvents = readEvents($eventPath);
    checkSame(1, count(eventsOfType($incrementalEvents, 'case:start')), 'Incremental run emits one case start.');
    checkSame(1, count(eventsOfType($incrementalEvents, 'case:result')), 'Incremental run emits one terminal result.');
    checkSame(1, count(eventsOfType($incrementalEvents, 'run:finish')), 'Incremental run ends with exactly one run finish event.');
}

// Sequential and parallel modes expose the same conceptual event model.
$root = makeTempDir('kaly-events-basic-');
writeBasicFixture($root);

foreach ([['--no-failed-history'], ['--no-failed-history', '--workers=2']] as $index => $modeArgs) {
    $parallel = in_array('--workers=2', $modeArgs, true);
    $path = $root . '/events-' . $index . '.ndjson';
    $result = runCli($root, array_merge($modeArgs, ['--events=' . $path, '--progress']));
    checkSame(1, $result['exit'], 'Mixed-outcome run exits 1.');
    check(str_contains($result['stdout'], 'FAILED'), 'Text reporting stays on stdout.');
    check(str_contains($result['stderr'], 'Running 4 case(s)'), 'Progress announces total work on stderr.');
    check(str_contains($result['stderr'], '1 passed, 1 failed, 1 errors, 1 skipped, 0 reused, 0 risky'), 'Progress distinguishes outcome categories.');
    $events = readEvents($path);
    checkSame(1, count(eventsOfType($events, 'run:start')), 'Run starts exactly once.');
    checkSame(1, count(eventsOfType($events, 'selection:complete')), 'Selection completion is represented once.');
    checkSame(1, count(eventsOfType($events, 'plan:complete')), 'Planning completion is represented once.');
    checkSame(4, count(eventsOfType($events, 'case:start')), 'Every planned case starts.');
    checkSame(4, count(eventsOfType($events, 'case:result')), 'Every planned case reaches a terminal event.');
    checkSame(1, count(eventsOfType($events, 'run:finish')), 'Run finishes exactly once.');
    $plan = eventsOfType($events, 'plan:complete')[0];
    checkSame(4, $plan['cases'] ?? null, 'Planning event agrees with four cases.');
    $finish = eventsOfType($events, 'run:finish')[0];
    checkSame(['passed' => 1, 'failed' => 1, 'error' => 1, 'skipped' => 1, 'risky' => 0], $finish['counts'] ?? null, 'Finish counters agree with consolidated results.');
    $failedEvents = array_values(array_filter(
        eventsOfType($events, 'case:result'),
        static fn (array $event): bool => ($event['status'] ?? null) === 'failed',
    ));
    checkSame(1, count($failedEvents), 'Exactly one failed terminal event exists.');
    check(($failedEvents[0]['message'] ?? '') !== '', 'Terminal failure events expose their message.');
    check(is_string($failedEvents[0]['location'] ?? null), 'Terminal failure events expose assertion location.');
    check(is_array($failedEvents[0]['definitionLocation'] ?? null), 'Terminal events expose definition location.');
    check(is_array($failedEvents[0]['callbackLocation'] ?? null), 'Terminal events expose callback location.');
    $selectionEvent = eventsOfType($events, 'selection:complete')[0];
    checkSame('full', $selectionEvent['selection'] ?? null, 'Selection events expose the scope selection.');
    checkSame(false, $selectionEvent['inventoryRestricted'] ?? null, 'Selection events expose inventory restriction.');
    checkSame(false, $selectionEvent['filtered'] ?? null, 'Selection events expose filtering.');
    $statuses = terminalStatuses($events);
    $actualStatuses = array_values($statuses);
    sort($actualStatuses);
    checkSame(['error', 'failed', 'passed', 'skipped'], $actualStatuses, 'Terminal event statuses agree with consolidated results.');

    foreach (eventsOfType($events, 'case:start') as $event) {
        check(is_int($event['workerId'] ?? null), 'Case start carries worker identity.');
    }

    if ($parallel) {
        $workerIds = array_values(array_unique(array_map(
            static fn (array $event): mixed => $event['workerId'] ?? null,
            eventsOfType($events, 'case:start'),
        )));
        check(count($workerIds) >= 1, 'Parallel events retain worker identity.');
    }
}

// Reused validation evidence is terminal, explicit, and has no fabricated start event.
$evidenceRoot = makeTempDir('kaly-events-evidence-');
putFile($evidenceRoot, 'bootstrap.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);
PHP_FIXTURE);
putFile($evidenceRoot, 'src/Subject.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace CacheFixture;

final class Subject
{
    public static function value(): int
    {
        return 42;
    }
}
PHP_FIXTURE);
putFile($evidenceRoot, 'tests/evidence.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('reusable value', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->reusable(\CacheFixture\Subject::class),
];
PHP_FIXTURE);
runGit($evidenceRoot, ['init', '-q']);
runGit($evidenceRoot, ['add', 'bootstrap.php', 'src/Subject.php', 'tests/evidence.test.php']);
runGit($evidenceRoot, ['commit', '-qm', 'initial']);
$write = runCli($evidenceRoot, ['--bootstrap=bootstrap.php', '--write-evidence=evidence.json', '--evidence-producer=events-ci', '--no-failed-history']);
checkSame(0, $write['exit'], 'Evidence production succeeds.');
runGit($evidenceRoot, ['notes', '--ref=kaly-tests', 'add', '-f', '-F', 'evidence.json', 'HEAD']);
$reuse = runCli($evidenceRoot, ['--bootstrap=bootstrap.php', '--reuse-from=HEAD', '--events=reuse.ndjson', '--progress', '--no-failed-history']);
checkSame(0, $reuse['exit'], 'Evidence reuse succeeds.');
$reuseEvents = readEvents($evidenceRoot . '/reuse.ndjson');
checkSame(0, count(eventsOfType($reuseEvents, 'case:start')), 'A reused case does not pretend to have started execution.');
$reuseResults = eventsOfType($reuseEvents, 'case:result');
checkSame(1, count($reuseResults), 'A reused case still has one terminal event.');
checkSame('validation-reuse', $reuseResults[0]['evidenceStatus'] ?? null, 'A reused terminal event is explicitly identifiable.');
checkSame(1, eventsOfType($reuseEvents, 'run:finish')[0]['reused'] ?? null, 'Run finish reports reused validation.');
check(str_contains($reuse['stderr'], '0 passed, 0 failed, 0 errors, 0 skipped, 1 reused'), 'Progress explicitly reports reused validation.');

// Worker crashes remain distinguishable and produce accepted terminal error events.
$crashRoot = makeTempDir('kaly-events-crash-');
putFile($crashRoot, 'tests/crash.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('before crash', function (): void {
        expect(1)->toBe(1);
    }),
    test('crashing case', function (): void {
        fwrite(STDERR, "simulated crash\n");
        exit(139);
    }),
    test('after crash', function (): void {
        expect(1)->toBe(1);
    }),
];
PHP_FIXTURE);
$crash = runCli($crashRoot, ['--workers=2', '--events=crash.ndjson', '--no-failed-history']);
checkSame(1, $crash['exit'], 'A crashed worker fails the run.');
$crashEvents = readEvents($crashRoot . '/crash.ndjson');
$workerErrors = eventsOfType($crashEvents, 'worker:error');
check($workerErrors !== [], 'Worker failure emits worker:error diagnostics.');
check(str_contains((string) ($workerErrors[0]['message'] ?? ''), 'Worker #'), 'Worker diagnostics identify the worker.');
$crashStatuses = terminalStatuses($crashEvents);
check(in_array('error', $crashStatuses, true), 'Unfinished cases receive accepted terminal error events.');
checkSame(1, count(eventsOfType($crashEvents, 'run:finish')), 'A supervised worker crash still completes the event stream.');
checkSame(false, eventsOfType($crashEvents, 'run:finish')[0]['successful'] ?? null, 'The finished crashed run is explicitly unsuccessful.');

// Empty selections and planning errors are represented rather than omitted.
$empty = runCli($root, ['--filter=/no-such-case/', '--events=empty.ndjson', '--no-failed-history']);
checkSame(0, $empty['exit'], 'An empty filtered selection exits successfully.');
$emptyEvents = readEvents($root . '/empty.ndjson');
checkSame(0, eventsOfType($emptyEvents, 'plan:complete')[0]['cases'] ?? null, 'Empty selection plans zero cases.');
checkSame('excluded_by_filters', eventsOfType($emptyEvents, 'run:finish')[0]['emptyReason'] ?? null, 'Empty selection finish carries its reason.');

$planningRoot = makeTempDir('kaly-events-planning-');
putFile($planningRoot, 'tests/broken.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('broken case', function (int $missing): void {}),
];
PHP_FIXTURE);
$planning = runCli($planningRoot, ['--events=planning.ndjson', '--no-failed-history']);
checkSame(1, $planning['exit'], 'Planning errors fail the run.');
$planningEvents = readEvents($planningRoot . '/planning.ndjson');
checkSame(1, eventsOfType($planningEvents, 'plan:complete')[0]['planningErrors'] ?? null, 'Planning errors are represented in plan completion.');
checkSame(1, eventsOfType($planningEvents, 'run:finish')[0]['planningErrors'] ?? null, 'Planning errors are represented in run finish.');
checkSame(0, count(eventsOfType($planningEvents, 'case:start')), 'Planning errors do not fabricate execution starts.');

// Event-stream write failure is isolated from validation execution.
$failureProbe = $root . '/failure-probe.ndjson';
$stream = new \Kaly\Tests\Reporting\EventStream($failureProbe, 'probe-run');
check($stream->emit('run:start'), 'Event stream initially accepts writes.');
$handleProperty = new ReflectionProperty(\Kaly\Tests\Reporting\EventStream::class, 'handle');
$handle = $handleProperty->getValue($stream);
check(is_resource($handle), 'Event stream test can reach its internal test probe handle.');
fclose($handle);
check(!$stream->emit('case:start', ['id' => 'probe', 'workerId' => 1]), 'A mid-stream write failure is reported as unsuccessful.');
check($stream->failure() !== null, 'The first stream failure is remembered.');
check(!$stream->emit('run:finish'), 'A failed stream cannot later advertise completion.');
check(!str_contains((string) file_get_contents($failureProbe), 'run:finish'), 'The partial stream has no finish event.');

// Worker cleanup failure after all cases produces diagnostics and a complete unsuccessful run.
$cleanupRoot = makeTempDir('kaly-events-cleanup-');
putFile($cleanupRoot, 'tests/resources.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;

final class ExplodingWorkerResource {}

return ResourceDefinitions::create()->factory(
    ExplodingWorkerResource::class,
    static fn (): ExplodingWorkerResource => new ExplodingWorkerResource(),
    static function (): void {
        throw new RuntimeException('worker teardown boom');
    },
    Scope::Worker,
);
PHP_FIXTURE);
putFile($cleanupRoot, 'tests/cleanup.test.php', <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('passes before cleanup failure', function (ExplodingWorkerResource $resource): void {
        \Kaly\Tests\expect($resource)->toBeInstanceOf(ExplodingWorkerResource::class);
    }),
];
PHP_FIXTURE);
$cleanup = runCli($cleanupRoot, ['--workers=2', '--events=cleanup.ndjson', '--progress']);
checkSame(1, $cleanup['exit'], 'Worker cleanup failure after green cases fails the run.');
$cleanupEvents = readEvents($cleanupRoot . '/cleanup.ndjson');
checkSame(1, count(eventsOfType($cleanupEvents, 'case:result')), 'Cleanup fixture completes its case before worker teardown.');
check(eventsOfType($cleanupEvents, 'worker:error') !== [], 'Worker cleanup failure emits worker:error.');
checkSame(1, eventsOfType($cleanupEvents, 'run:finish')[0]['runtimeErrors'] ?? null, 'Run finish counts worker cleanup diagnostics.');
check(str_contains($cleanup['stderr'], '1 passed'), 'Progress reflects the completed case before cleanup failure.');

// Output-path collisions and unwritable streams fail explicitly before a run is advertised complete.
putFile($root, 'same.json', '{}');
$collision = runCli($root, ['--json=same.json', '--events=same.json', '--no-failed-history']);
checkSame(2, $collision['exit'], 'Report/event path collision is invalid.');
check(str_contains($collision['stderr'], 'cannot write to the same file'), 'Path collision diagnostics are explicit.');
$dotCollision = runCli($root, ['--json=./same.json', '--events=same.json', '--no-failed-history']);
checkSame(2, $dotCollision['exit'], 'Dot aliases are rejected as output collisions.');
$parentCollision = runCli($root, ['--json=reports/../same.json', '--events=same.json', '--no-failed-history']);
checkSame(2, $parentCollision['exit'], 'Parent-segment aliases are rejected as output collisions.');
$absoluteCollision = runCli($root, ['--json=' . $root . '/same.json', '--events=same.json', '--no-failed-history']);
checkSame(2, $absoluteCollision['exit'], 'Absolute/relative aliases are rejected as output collisions.');
if (PHP_OS_FAMILY !== 'Windows') {
    $eventsTarget = $root . '/events-target.ndjson';
    $eventsAlias = $root . '/events-alias.ndjson';
    check(symlink($eventsTarget, $eventsAlias), 'Fixture symlink can be created.');
    $symlinkCollision = runCli($root, ['--json=events-target.ndjson', '--events=events-alias.ndjson', '--no-failed-history']);
    checkSame(2, $symlinkCollision['exit'], 'Existing symlink aliases are rejected as output collisions.');
    mkdir($root . '/actual/child', 0o777, true);
    check(symlink($root . '/actual/child', $root . '/alias'), 'Fixture directory symlink can be created.');
    putFile($root, 'actual/same.json', '{}');
    $symlinkParentCollision = runCli($root, ['--json=actual/same.json', '--events=alias/../same.json', '--no-failed-history']);
    checkSame(2, $symlinkParentCollision['exit'], 'Symlinked parent segments are resolved before dot-dot collapse.');
}
$historyCollision = runCli($root, ['--events=.kaly-tests/failed.json']);
checkSame(2, $historyCollision['exit'], 'Event output cannot overwrite failure history.');
check(str_contains($historyCollision['stderr'], 'failure history'), 'History collision diagnostics are explicit.');
$unwritable = runCli($root, ['--events=missing-dir/events.ndjson', '--no-failed-history']);
checkSame(2, $unwritable['exit'], 'An event file that cannot be opened fails explicitly.');
check(str_contains($unwritable['stderr'], 'Cannot open event stream'), 'Event open failure is explicit.');
check(!is_file($root . '/missing-dir/events.ndjson'), 'An unopened event path is not silently advertised.');

// Without opt-in flags, stdout/stderr contracts remain unchanged: no progress lines or event file.
$default = runCli($root, ['--no-failed-history']);
checkSame(1, $default['exit'], 'Default mixed run behavior is unchanged.');
check(!str_contains($default['stderr'], 'passed,'), 'Progress is disabled by default.');
check(!is_file($root . '/events.ndjson'), 'No implicit event stream is written.');

fwrite(STDOUT, 'Events contract: ' . EventsHarnessState::$checks . " checks passed.\n");
