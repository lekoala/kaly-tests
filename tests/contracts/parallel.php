<?php

declare(strict_types=1);

/**
 * Independent contract harness for parallel execution, contexts, IPC fault
 * tolerance, isolation, and CI reporting (JSON + JUnit XML).
 *
 * Uses explicit check helpers and never relies on PHP assert() or the runner
 * itself to judge correctness.
 */

use Kaly\Tests\Definition\DiscoveredTest;
use Kaly\Tests\Execution\Parallel\NdjsonChannel;
use Kaly\Tests\Execution\Parallel\WorkerPool;
use Kaly\Tests\Execution\TestStatus;
use Kaly\Tests\Planning\CasePlan;
use Kaly\Tests\Planning\Planner;
use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Reporting\TextReporter;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\ResourceException;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;
use Kaly\Tests\Runtime;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Harness.php';

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if ($expectedAssertions !== false && (string) ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: zend.assertions mismatch in parallel harness.' . "\n");
    exit(1);
}

echo 'Parallel contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

function removeFile(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    set_error_handler(static fn (): bool => true);

    try {
        unlink($path);
    } finally {
        restore_error_handler();
    }
}

/**
 * @param list<string> $args
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runCli(string $cwd, array $args): array
{
    $bin = dirname(__DIR__, 2) . '/bin/kaly-tests';
    $command = array_merge([PHP_BINARY, $bin], $args);
    $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-cli-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-cli-err-');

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
        removeFile($stdoutFile);
        removeFile($stderrFile);
        fwrite(STDERR, 'FAIL: Cannot launch CLI process.' . "\n");
        exit(1);
    }

    fclose($pipes[0]);
    $exit = proc_close($process);
    $stdout = (string) file_get_contents($stdoutFile);
    $stderr = (string) file_get_contents($stderrFile);
    removeFile($stdoutFile);
    removeFile($stderrFile);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

function isProcessAlive(int $pid): bool
{
    if ($pid <= 0) {
        return false;
    }

    if (PHP_OS_FAMILY === 'Windows') {
        $pipes = [];
        $process = proc_open(
            ['tasklist', '/FI', 'PID eq ' . $pid, '/NH'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!is_resource($process)) {
            return true;
        }

        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return preg_match('/(^|\s)' . $pid . '(\s|$)/m', $output) === 1;
    }

    if (function_exists('posix_kill')) {
        set_error_handler(static fn (): bool => true);

        try {
            return posix_kill($pid, 0);
        } finally {
            restore_error_handler();
        }
    }

    return true;
}

function waitForProcessExit(int $pid, int $timeoutMs = 3000): bool
{
    $deadline = microtime(true) + $timeoutMs / 1000;

    do {
        if (!isProcessAlive($pid)) {
            return true;
        }

        usleep(20_000);
    } while (microtime(true) < $deadline);

    return !isProcessAlive($pid);
}

function killProcess(int $pid): void
{
    if ($pid <= 0) {
        return;
    }

    if (PHP_OS_FAMILY === 'Windows') {
        $pipes = [];
        $process = proc_open(
            ['taskkill', '/F', '/PID', (string) $pid],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (is_resource($process)) {
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }

        return;
    }

    if (function_exists('posix_kill')) {
        set_error_handler(static fn (): bool => true);

        try {
            posix_kill($pid, 9);
        } finally {
            restore_error_handler();
        }
    }
}

/**
 * Stream wrapper that accepts at most three bytes per write, to exercise the
 * partial-write loop in NdjsonChannel::append().
 */
final class PartialWriteStream
{
    public static string $contents = '';

    /** @var resource|null */
    public mixed $context = null;

    private int $position = 0;

    public function stream_open(string $path, string $mode): bool
    {
        if (str_contains($mode, 'w')) {
            self::$contents = '';
        }

        $this->position = strlen(self::$contents);

        return true;
    }

    public function stream_write(string $data): int
    {
        $chunk = substr($data, 0, 3);
        self::$contents .= $chunk;
        $this->position += strlen($chunk);

        return strlen($chunk);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void {}

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$contents);
    }

    public function stream_stat(): array
    {
        return [];
    }
}

// ---------------------------------------------------------------------------
// 1. RunContext & WorkerContext contracts (ResourceDefinitions + Runtime)
// ---------------------------------------------------------------------------
$rejectedRunContext = false;

try {
    ResourceDefinitions::create()->factory(RunContext::class, static fn (): RunContext => new RunContext('x', 'y', 1));
} catch (ResourceException) {
    $rejectedRunContext = true;
}

check($rejectedRunContext, 'RunContext cannot be registered manually in ResourceDefinitions.');

$rejectedWorkerContext = false;

try {
    ResourceDefinitions::create()->factory(
        WorkerContext::class,
        static fn (): WorkerContext => new WorkerContext(new RunContext('x', 'y', 1), 1, 1),
    );
} catch (ResourceException) {
    $rejectedWorkerContext = true;
}

check($rejectedWorkerContext, 'WorkerContext cannot be registered manually in ResourceDefinitions.');

final class ContextConsumer
{
    public function __construct(
        public readonly RunContext $run,
        public readonly WorkerContext $worker,
    ) {}
}

$runtimeResources = ResourceDefinitions::create()
    ->factory(
        ContextConsumer::class,
        static fn (RunContext $run, WorkerContext $worker): ContextConsumer => new ContextConsumer($run, $worker),
    );

$runtime = new Runtime($runtimeResources);
$runtimeSummary = $runtime->invoke(static function (ContextConsumer $consumer, WorkerContext $direct): array {
    return [
        'sameRun' => $consumer->run->id === $direct->run->id,
        'composition' => $consumer->run->composition,
        'workerCount' => $consumer->run->workerCount,
        'workerId' => $consumer->worker->id,
        'pidPositive' => $consumer->worker->pid > 0,
    ];
});

checkSame(true, $runtimeSummary['sameRun'], 'Runtime::invoke shares the same RunContext across factory and callback.');
checkSame('runtime', $runtimeSummary['composition'], 'Runtime::invoke sets composition to runtime.');
checkSame(1, $runtimeSummary['workerCount'], 'Runtime::invoke sets workerCount to 1.');
checkSame(1, $runtimeSummary['workerId'], 'Runtime::invoke sets worker id to 1.');
checkSame(true, $runtimeSummary['pidPositive'], 'Runtime::invoke sets a positive PID.');

// ---------------------------------------------------------------------------
// 2. CLI validation for --workers and --worker-timeout
// ---------------------------------------------------------------------------
$tempDirs = [];

// A failed check calls exit(), which skips the finally block. Clean up on
// shutdown as well so a red run cannot leak the directories it created.
register_shutdown_function(static function () use (&$tempDirs): void {
    foreach ($tempDirs as $dir) {
        removeTree($dir);
    }
});

try {
    $cliValidationDir = makeTempDir('kaly-parallel-cli');
    $tempDirs[] = $cliValidationDir;

    $badWorkersZero = runCli($cliValidationDir, ['--workers=0']);
    checkSame(2, $badWorkersZero['exit'], '--workers=0 exits with code 2.');

    $badWorkersAlpha = runCli($cliValidationDir, ['--workers=abc']);
    checkSame(2, $badWorkersAlpha['exit'], '--workers=abc exits with code 2.');

    $badTimeout = runCli($cliValidationDir, ['--worker-timeout=-5']);
    checkSame(2, $badTimeout['exit'], '--worker-timeout=-5 exits with code 2.');

    $badSlowestNegative = runCli($cliValidationDir, ['--slowest=-1']);
    checkSame(2, $badSlowestNegative['exit'], '--slowest=-1 exits with code 2.');

    $badSlowestAlpha = runCli($cliValidationDir, ['--slowest=abc']);
    checkSame(2, $badSlowestAlpha['exit'], '--slowest=abc exits with code 2.');

    $badSlowestMsNegative = runCli($cliValidationDir, ['--slowest-ms=-1']);
    checkSame(2, $badSlowestMsNegative['exit'], '--slowest-ms=-1 exits with code 2.');

    $badSlowestMsAlpha = runCli($cliValidationDir, ['--slowest-ms=abc']);
    checkSame(2, $badSlowestMsAlpha['exit'], '--slowest-ms=abc exits with code 2.');

    // -----------------------------------------------------------------------
    // 3. Sequential vs parallel equivalence, worker reuse, stdout noise,
    //    JSON + JUnit XML reporting
    // -----------------------------------------------------------------------
    $equivDir = makeTempDir('kaly-parallel-equiv');
    $tempDirs[] = $equivDir;

    putFile($equivDir, 'tests/resources.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;

final class WorkerCounter
{
    public static int $created = 0;

    public function __construct(
        public readonly int $instanceNumber,
        public readonly string $runId,
        public readonly int $workerId,
        public readonly int $workerCount,
    ) {}
}

return ResourceDefinitions::create()
    ->factory(
        WorkerCounter::class,
        static function (RunContext $run, WorkerContext $worker): WorkerCounter {
            WorkerCounter::$created++;

            return new WorkerCounter(WorkerCounter::$created, $run->id, $worker->id, $run->workerCount);
        },
        scope: Scope::Worker,
    )
    ->tag(WorkerCounter::class, 'counter');
PHP);

    putFile($equivDir, 'tests/alpha.test.php', <<<'PHP'
<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('alpha passes with noisy stdout', function (WorkerCounter $counter): void {
        echo "NOISY STDOUT THAT MUST NOT BREAK PROTOCOL\n";
        fwrite(STDERR, "NOISY STDERR\n");
        expect($counter->instanceNumber)->toBe(1);
        expect($counter->runId !== '')->toBeTrue();
    }),
    test('alpha dataset', function (int $a, int $b): void {
        expect($a + $b)->toBeGreaterThan(0);
    })
        ->withNamed('one', ['a' => 1, 'b' => 2])
        ->withNamed('two', ['a' => 3, 'b' => 4]),
];
PHP);

    putFile($equivDir, 'tests/beta.test.php', <<<'PHP'
<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('beta fails intentionally', function (WorkerCounter $counter): void {
        expect($counter->instanceNumber)->toBe(1);
        expect(1)->toBe(2);
    }),
    test('beta skipped', function (): void {
        expect(true)->toBeTrue();
    })->skip('not ready yet'),
];
PHP);

    putFile($equivDir, 'tests/gamma.test.php', <<<'PHP'
<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('gamma reuses worker resource', function (WorkerCounter $counter): void {
        expect($counter->instanceNumber)->toBe(1);
    }),
];
PHP);

    putFile($equivDir, 'tests/delta.test.php', <<<'PHP'
<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('delta also reuses worker resource', function (WorkerCounter $counter): void {
        expect($counter->instanceNumber)->toBe(1);
    }),
];
PHP);

    putFile($equivDir, 'tests/ObjectParallelTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\Dataset;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class ObjectParallelTest extends TestCase
{
    #[Dataset(['one' => [], 'two' => []])]
    public function testWorkerComposition(WorkerCounter $counter): void
    {
        expect($counter->instanceNumber)->toBe(1);
        expect($counter->workerId)->toBeGreaterThan(0);
    }
}
PHP);

    $seqJson = $equivDir . '/seq.json';
    $parJson = $equivDir . '/par.json';
    $seqJunit = $equivDir . '/seq.xml';
    $parJunit = $equivDir . '/par.xml';

    $seq = runCli($equivDir, ['--workers=1', '--slowest-ms=0', '--json=' . $seqJson, '--junit=' . $seqJunit]);
    $par = runCli($equivDir, ['--workers=2', '--slowest-ms=0', '--json=' . $parJson, '--junit=' . $parJunit]);

    checkSame(1, $seq['exit'], 'Sequential run exits 1 due to intentional failure.');
    checkSame(1, $par['exit'], 'Parallel run exits 1 due to intentional failure.');

    $seqDoc = json_decode((string) file_get_contents($seqJson), true, 512, JSON_THROW_ON_ERROR);
    $parDoc = json_decode((string) file_get_contents($parJson), true, 512, JSON_THROW_ON_ERROR);

    checkSame(1, $seqDoc['workerCount'], 'Sequential JSON reports workerCount=1.');
    checkSame(2, $parDoc['workerCount'], 'Parallel JSON reports workerCount=2.');
    check($seqDoc['runId'] !== $parDoc['runId'], 'Distinct runs have distinct runIds.');
    checkSame('default', $parDoc['composition'], 'Default resources file reports composition=default.');
    checkSame(2, count($parDoc['workers']), 'Parallel JSON includes 2 worker summaries.');
    check(isset($parDoc['resourceStats']['WorkerCounter']), 'Parallel JSON includes resourceStats for WorkerCounter.');
    checkSame('worker', $parDoc['resourceStats']['WorkerCounter']['scope'], 'WorkerCounter scope is worker.');
    check(
        $parDoc['resourceStats']['WorkerCounter']['acquisitions'] <= 2,
        'WorkerCounter is acquired at most once per worker across 5 test files.',
    );

    $seqCases = array_map(static fn (array $c): array => ['id' => $c['id'], 'status' => $c['status']], $seqDoc['tests']);
    $parCases = array_map(static fn (array $c): array => ['id' => $c['id'], 'status' => $c['status']], $parDoc['tests']);
    checkSame($seqCases, $parCases, 'Parallel run produces exact same ordered case IDs and statuses as sequential run.');

    $workerIdsSeen = array_unique(array_map(static fn (array $c): int => $c['workerId'], $parDoc['tests']));
    check(count($workerIdsSeen) >= 1, 'Each parallel case records its workerId.');
    check(str_contains($par['stdout'], 'Worker #1'), 'Parallel text report displays per-worker summary.');
    check(!str_contains($seq['stdout'], 'Worker #1'), 'Sequential text report omits per-worker summary.');
    check(str_contains($seq['stdout'], 'Slowest cases:'), 'Sequential text report displays slow cases.');
    check(str_contains($par['stdout'], 'Slowest cases:'), 'Parallel text report displays slow cases.');
    check(str_contains($seq['stdout'], 'Resource costs:'), 'Sequential text report displays resource costs.');
    check(str_contains($par['stdout'], 'Resource costs:'), 'Parallel text report displays resource costs.');

    $noPerformance = runCli($equivDir, ['--workers=1', '--slowest=0']);
    checkSame(1, $noPerformance['exit'], 'A run with --slowest=0 preserves the test outcome.');
    check(!str_contains($noPerformance['stdout'], 'Slowest cases:'), '--slowest=0 omits slow cases.');
    check(!str_contains($noPerformance['stdout'], 'Resource costs:'), '--slowest=0 omits resource costs.');

    $defaultPerformanceJson = $equivDir . '/default-performance.json';
    $defaultPerformance = runCli($equivDir, ['--workers=1', '--json=' . $defaultPerformanceJson]);
    checkSame(1, $defaultPerformance['exit'], 'A default-threshold run preserves the test outcome.');
    $defaultPerformanceDoc = json_decode((string) file_get_contents($defaultPerformanceJson), true, 512, JSON_THROW_ON_ERROR);
    $performanceThresholdMs = (float) TextReporter::DEFAULT_SLOWEST_MS;
    $hasSlowCase = false;

    foreach ($defaultPerformanceDoc['tests'] as $case) {
        if (($case['durationMs'] ?? 0.0) >= $performanceThresholdMs) {
            $hasSlowCase = true;
            break;
        }
    }

    $hasCostlyResource = false;

    foreach ($defaultPerformanceDoc['resourceStats'] as $stats) {
        if (($stats['acquisitionMs'] ?? 0.0) + ($stats['cleanupMs'] ?? 0.0) >= $performanceThresholdMs) {
            $hasCostlyResource = true;
            break;
        }
    }

    checkSame($hasSlowCase, str_contains($defaultPerformance['stdout'], 'Slowest cases:'), 'The default slow-case threshold follows measured case durations.');
    checkSame($hasCostlyResource, str_contains($defaultPerformance['stdout'], 'Resource costs:'), 'The default resource-cost threshold follows measured resource costs.');

    putenv('FORCE_COLOR=1');
    $forcedColor = runCli($equivDir, ['--workers=1']);
    putenv('FORCE_COLOR');
    check(str_contains($forcedColor['stdout'], "\033[32m"), 'FORCE_COLOR=1 enables colors through a piped child process.');

    putenv('FORCE_COLOR=0');
    $unforcedColor = runCli($equivDir, ['--workers=1']);
    putenv('FORCE_COLOR');
    check(!str_contains($unforcedColor['stdout'], "\033["), 'FORCE_COLOR=0 keeps automatic piped-output detection.');

    putenv('FORCE_COLOR=1');
    putenv('NO_COLOR=1');
    $noColorWins = runCli($equivDir, ['--workers=1']);
    putenv('FORCE_COLOR');
    putenv('NO_COLOR');
    check(!str_contains($noColorWins['stdout'], "\033["), 'NO_COLOR takes precedence over FORCE_COLOR.');

    $oneSlow = runCli($equivDir, ['--workers=2', '--slowest=1', '--slowest-ms=0']);
    checkSame(1, $oneSlow['exit'], 'A run with --slowest=1 preserves the test outcome.');
    $slowMatches = [];
    check(
        preg_match('/Slowest cases:\n(?<section>.*?)(?:Resource costs:|Phases:)/s', $oneSlow['stdout'], $slowMatches) === 1,
        'The CLI slow-case section can be isolated.',
    );
    checkSame(
        1,
        preg_match_all('/^  [0-9]/m', $slowMatches['section'] ?? ''),
        '--slowest=1 limits the parallel text report to one slow case.',
    );

    // Verify JUnit XML validity and logical stability between --workers=1 and --workers=2
    $seqXml = simplexml_load_file($seqJunit);
    $parXml = simplexml_load_file($parJunit);
    check($seqXml instanceof SimpleXMLElement, 'Sequential JUnit XML is valid XML.');
    check($parXml instanceof SimpleXMLElement, 'Parallel JUnit XML is valid XML.');
    checkSame((string) $seqXml['name'], (string) $parXml['name'], 'JUnit root testsuites name matches.');
    checkSame((string) $seqXml['tests'], (string) $parXml['tests'], 'JUnit total test count matches.');
    checkSame((string) $seqXml['failures'], (string) $parXml['failures'], 'JUnit failure count matches.');
    checkSame((string) $seqXml['skipped'], (string) $parXml['skipped'], 'JUnit skipped count matches.');

    $extractSuites = static function (SimpleXMLElement $root): array {
        $suites = [];

        foreach ($root->testsuite as $suite) {
            $cases = [];

            foreach ($suite->testcase as $case) {
                $cases[] = [
                    'name' => (string) $case['name'],
                    'classname' => (string) $case['classname'],
                    'hasFailure' => isset($case->failure),
                    'hasError' => isset($case->error),
                    'skippedMessage' => isset($case->skipped) ? (string) $case->skipped['message'] : null,
                ];
            }

            $suites[(string) $suite['name']] = $cases;
        }

        return $suites;
    };

    checkSame(
        $extractSuites($seqXml),
        $extractSuites($parXml),
        'JUnit XML structure and case identities are identical between --workers=1 and --workers=2.',
    );

    // -----------------------------------------------------------------------
    // 4. Protocol fault injection with fake workers (M0 + M2)
    // -----------------------------------------------------------------------
    $faultDir = makeTempDir('kaly-parallel-faults');
    $tempDirs[] = $faultDir;

    $fileA = putFile($faultDir, 'tests/a.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;
return [
    test('case a1', fn () => expect(true)->toBeTrue()),
    test('case a2', fn () => expect(true)->toBeTrue()),
];
PHP);

    $fileB = putFile($faultDir, 'tests/b.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;
return [
    test('case b1', fn () => expect(true)->toBeTrue()),
];
PHP);

    $discovered = [
        new DiscoveredTest('tests/a.test.php::case a1', $fileA, test('case a1', static fn () => expect(true)->toBeTrue())),
        new DiscoveredTest('tests/a.test.php::case a2', $fileA, test('case a2', static fn () => expect(true)->toBeTrue())),
        new DiscoveredTest('tests/b.test.php::case b1', $fileB, test('case b1', static fn () => expect(true)->toBeTrue())),
    ];
    $plans = (new Planner(ResourceDefinitions::create()))->planAll($discovered)->plans;

    // 4a. Crash before hello
    $crashBeforeHello = putFile($faultDir, 'fake-crash-hello.php', <<<'PHP'
<?php
fwrite(STDERR, "fatal startup error\n");
exit(17);
PHP);

    $poolCrashHello = new WorkerPool(
        $faultDir,
        dirname(__DIR__, 2) . '/bin/kaly-tests',
        null,
        null,
        new RunContext('run-crash-hello', 'default', 2),
        10,
        static fn (int $workerId, string $workerDir): array => [PHP_BINARY, $crashBeforeHello, $workerDir],
    );
    $resCrashHello = $poolCrashHello->run($plans);
    checkSame(1, $resCrashHello->exitCode(), 'Crash before hello fails the run.');
    check($resCrashHello->runtimeErrors !== [], 'Crash before hello records runtime errors.');
    checkSame(3, count($resCrashHello->missingIds()), 'All expected cases are reported as missing when workers crash before hello.');

    // 4b. Crash mid-unit on worker 1 while worker 2 finishes normally (no fail-fast + partial preservation)
    $crashMidUnit = putFile($faultDir, 'fake-crash-mid.php', <<<'PHP'
<?php
$workerDir = $argv[1];
$job = json_decode((string) file_get_contents($workerDir . '/job.json'), true);
$events = $workerDir . '/events.ndjson';
$inbox = $workerDir . '/inbox.ndjson';
$emit = static function (array $msg) use ($events): void {
    file_put_contents($events, json_encode($msg) . "\n", FILE_APPEND | LOCK_EX);
};
$emit(['v' => 1, 'type' => 'hello', 'workerId' => $job['workerId'], 'pid' => getmypid()]);
$offset = 0;
while (true) {
    clearstatcache(true, $inbox);
    if (is_file($inbox)) {
        $handle = fopen($inbox, 'rb');
        fseek($handle, $offset);
        while (($line = fgets($handle)) !== false) {
            if (!str_ends_with($line, "\n")) {
                break;
            }
            $offset = (int) ftell($handle);
            $cmd = json_decode(trim($line), true);
            if ($cmd['type'] === 'shutdown') {
                $emit(['v' => 1, 'type' => 'worker:done', 'workerResources' => [], 'resourceStats' => []]);
                fclose($handle);
                exit(0);
            }
            if ($cmd['type'] === 'unit') {
                if (count($cmd['expectedIds']) === 2) {
                    $firstId = $cmd['expectedIds'][0];
                    $emit([
                        'v' => 1,
                        'type' => 'case:result',
                        'unitId' => $cmd['unitId'],
                        'id' => $firstId,
                        'status' => 'passed',
                        'message' => '',
                        'assertions' => 1,
                        'durationMs' => 1.0,
                        'acquisitionMs' => 0.1,
                        'testMs' => 0.8,
                        'cleanupMs' => 0.1,
                        'resources' => [],
                        'location' => null,
                    ]);
                    fwrite(STDERR, "segmentation fault simulation\n");
                    exit(139);
                }
                foreach ($cmd['expectedIds'] as $id) {
                    $emit([
                        'v' => 1,
                        'type' => 'case:result',
                        'unitId' => $cmd['unitId'],
                        'id' => $id,
                        'status' => 'passed',
                        'message' => '',
                        'assertions' => 1,
                        'durationMs' => 1.0,
                        'acquisitionMs' => 0.1,
                        'testMs' => 0.8,
                        'cleanupMs' => 0.1,
                        'resources' => [],
                        'location' => null,
                    ]);
                }
                $emit(['v' => 1, 'type' => 'unit:done', 'unitId' => $cmd['unitId'], 'busyMs' => 1.0]);
            }
        }
        fclose($handle);
    }
    usleep(2000);
}
PHP);

    $poolCrashMid = new WorkerPool(
        $faultDir,
        dirname(__DIR__, 2) . '/bin/kaly-tests',
        null,
        null,
        new RunContext('run-crash-mid', 'default', 2),
        10,
        static fn (int $workerId, string $workerDir): array => [PHP_BINARY, $crashMidUnit, $workerDir],
    );
    $resCrashMid = $poolCrashMid->run($plans);
    checkSame(1, $resCrashMid->exitCode(), 'Mid-unit crash fails the run.');
    checkSame(TestStatus::Passed, $resCrashMid->results[0]->status, 'Valid result before crash (case a1) is preserved.');
    checkSame(TestStatus::Error, $resCrashMid->results[1]->status, 'Remaining case in crashed unit (case a2) is synthesized as Error.');
    check(
        str_contains($resCrashMid->results[1]->message, 'segmentation fault simulation'),
        'Synthesized crash error includes worker stderr tail.',
    );
    checkSame(TestStatus::Passed, $resCrashMid->results[2]->status, 'No fail-fast: worker 2 completes unit B (case b1) normally.');

    // 4c. Malformed JSON, unknown case ID, and duplicate case ID
    $protocolBad = putFile($faultDir, 'fake-bad-protocol.php', <<<'PHP'
<?php
$workerDir = $argv[1];
$job = json_decode((string) file_get_contents($workerDir . '/job.json'), true);
$events = $workerDir . '/events.ndjson';
$inbox = $workerDir . '/inbox.ndjson';
$emit = static function (array $msg) use ($events): void {
    file_put_contents($events, json_encode($msg) . "\n", FILE_APPEND | LOCK_EX);
};
$emit(['v' => 1, 'type' => 'hello', 'workerId' => $job['workerId'], 'pid' => getmypid()]);
$offset = 0;
while (true) {
    clearstatcache(true, $inbox);
    if (is_file($inbox)) {
        $handle = fopen($inbox, 'rb');
        fseek($handle, $offset);
        while (($line = fgets($handle)) !== false) {
            if (!str_ends_with($line, "\n")) {
                break;
            }
            $offset = (int) ftell($handle);
            $cmd = json_decode(trim($line), true);
            if ($cmd['type'] === 'shutdown') {
                $emit(['v' => 1, 'type' => 'worker:done', 'workerResources' => [], 'resourceStats' => []]);
                fclose($handle);
                exit(0);
            }
            if ($cmd['type'] === 'unit') {
                file_put_contents($events, "{not valid json\n", FILE_APPEND | LOCK_EX);
                $emit(['v' => 1, 'type' => 'case:result', 'id' => 'unknown::case', 'status' => 'passed']);
                foreach ($cmd['expectedIds'] as $id) {
                    $emit(['v' => 1, 'type' => 'case:result', 'unitId' => $cmd['unitId'], 'id' => $id, 'status' => 'passed', 'assertions' => 1]);
                }
                // Emit duplicate of first id
                $emit(['v' => 1, 'type' => 'case:result', 'unitId' => $cmd['unitId'], 'id' => $cmd['expectedIds'][0], 'status' => 'passed', 'assertions' => 1]);
                $emit(['v' => 1, 'type' => 'unit:done', 'unitId' => $cmd['unitId'], 'busyMs' => 1.0]);
            }
        }
        fclose($handle);
    }
    usleep(2000);
}
PHP);

    $poolBadProtocol = new WorkerPool(
        $faultDir,
        dirname(__DIR__, 2) . '/bin/kaly-tests',
        null,
        null,
        new RunContext('run-bad-proto', 'default', 1),
        10,
        static fn (int $workerId, string $workerDir): array => [PHP_BINARY, $protocolBad, $workerDir],
    );
    $resBadProto = $poolBadProtocol->run($plans);
    checkSame(1, $resBadProto->exitCode(), 'Protocol violations fail the run even if all cases passed.');
    $errorMessages = implode("\n", array_map(static fn (array $e): string => $e['message'], $resBadProto->runtimeErrors));
    check(str_contains($errorMessages, 'Malformed protocol line'), 'Malformed JSON line is reported.');
    check(str_contains($errorMessages, 'Unexpected case id'), 'Unknown case ID is reported.');
    check(str_contains($errorMessages, 'Duplicate case id'), 'Duplicate case ID is reported.');

    // 4d. NDJSON append completes short writes
    PartialWriteStream::$contents = '';
    check(stream_wrapper_register('kaly-partial', PartialWriteStream::class), 'The partial-write stream wrapper registers.');
    NdjsonChannel::append('kaly-partial://events', ['v' => 1, 'type' => 'partial']);
    stream_wrapper_unregister('kaly-partial');
    check(str_ends_with(PartialWriteStream::$contents, "\n"), 'NDJSON append terminates the protocol line.');
    checkSame(
        ['v' => 1, 'type' => 'partial'],
        json_decode(trim(PartialWriteStream::$contents), true, 512, JSON_THROW_ON_ERROR),
        'NDJSON append completes a short write instead of truncating it.',
    );

    // 4e. Protocol state validation: duplicate hello, unit membership, unitId
    $hardeningWorker = putFile($faultDir, 'fake-hardening.php', <<<'PHP'
<?php
$workerDir = $argv[1];
$mode = $argv[2] ?? 'wrong-unit';
$job = json_decode((string) file_get_contents($workerDir . '/job.json'), true);
$events = $workerDir . '/events.ndjson';
$inbox = $workerDir . '/inbox.ndjson';
$emit = static function (array $msg) use ($events): void {
    file_put_contents($events, json_encode($msg) . "\n", FILE_APPEND | LOCK_EX);
};
$emit(['v' => 1, 'type' => 'hello', 'workerId' => $job['workerId'], 'pid' => getmypid()]);

if ($mode === 'wrong-unit') {
    $emit(['v' => 1, 'type' => 'hello', 'workerId' => $job['workerId'], 'pid' => getmypid()]);
}

$offset = 0;

while (true) {
    clearstatcache(true, $inbox);
    if (is_file($inbox)) {
        $handle = fopen($inbox, 'rb');
        fseek($handle, $offset);
        while (($line = fgets($handle)) !== false) {
            if (!str_ends_with($line, "\n")) {
                break;
            }
            $offset = (int) ftell($handle);
            $cmd = json_decode(trim($line), true);
            if ($cmd['type'] === 'shutdown') {
                $emit(['v' => 1, 'type' => 'worker:done', 'workerResources' => [], 'resourceStats' => []]);
                fclose($handle);
                exit(0);
            }
            if ($cmd['type'] !== 'unit') {
                continue;
            }
            if ($mode === 'done-while-active') {
                $emit(['v' => 1, 'type' => 'worker:done', 'workerResources' => [], 'resourceStats' => []]);
                fclose($handle);
                exit(0);
            }
            $firstOfTwo = count($cmd['expectedIds']) === 2;
            foreach ($cmd['expectedIds'] as $index => $id) {
                if ($mode === 'wrong-unit' && $firstOfTwo && $index === 0) {
                    $emit(['v' => 1, 'type' => 'case:result', 'unitId' => 999, 'id' => $id, 'status' => 'passed', 'assertions' => 1]);
                }
                $emit(['v' => 1, 'type' => 'case:result', 'unitId' => $cmd['unitId'], 'id' => $id, 'status' => 'passed', 'assertions' => 1]);
                if ($mode === 'wrong-unit' && $firstOfTwo && $index === 0) {
                    $emit(['v' => 1, 'type' => 'case:result', 'unitId' => $cmd['unitId'], 'id' => $id, 'status' => 'passed', 'assertions' => 1]);
                }
            }
            $unitId = $mode === 'wrong-unit-done' && $firstOfTwo ? 999 : $cmd['unitId'];
            $emit(['v' => 1, 'type' => 'unit:done', 'unitId' => $unitId, 'busyMs' => 1.0]);
        }
        fclose($handle);
    }
    usleep(2000);
}
PHP);

    $poolHardening = new WorkerPool(
        $faultDir,
        dirname(__DIR__, 2) . '/bin/kaly-tests',
        null,
        null,
        new RunContext('run-hardening', 'default', 1),
        10,
        static fn (int $workerId, string $workerDir): array => [PHP_BINARY, $hardeningWorker, $workerDir, 'wrong-unit'],
    );
    $resHardening = $poolHardening->run($plans);
    checkSame(1, $resHardening->exitCode(), 'Duplicate hello, wrong unit id and duplicate result fail the run.');
    $hardeningMessages = implode("\n", array_map(static fn (array $e): string => $e['message'], $resHardening->runtimeErrors));
    check(str_contains($hardeningMessages, 'Duplicate hello'), 'Duplicate hello is reported.');
    check(str_contains($hardeningMessages, 'does not match active unit'), 'A result for another unit is rejected.');
    check(str_contains($hardeningMessages, 'Duplicate case id'), 'A duplicate result is reported again.');
    checkSame(3, count($resHardening->results), 'Rejected duplicate results do not enter the normal result list.');
    checkSame(3, $resHardening->assertions(), 'Rejected duplicate results do not inflate assertion totals.');

    $protocolPlan = new TestPlan(
        'tests/protocol.test.php',
        'tests/protocol.test.php',
        test('protocol dummy', static function (): void {}),
        [
            new CasePlan('tests/protocol.test.php::one', [], [], []),
            new CasePlan('tests/protocol.test.php::two', [], [], []),
        ],
        null,
    );
    checkSame(2, count($protocolPlan->cases), 'A two-case plan is available for protocol checks.');

    $poolWrongDone = new WorkerPool(
        $faultDir,
        dirname(__DIR__, 2) . '/bin/kaly-tests',
        null,
        null,
        new RunContext('run-wrong-done', 'default', 1),
        10,
        static fn (int $workerId, string $workerDir): array => [PHP_BINARY, $hardeningWorker, $workerDir, 'wrong-unit-done'],
    );
    $resWrongDone = $poolWrongDone->run([$protocolPlan]);
    checkSame(1, $resWrongDone->exitCode(), 'A mismatched unit:done fails the run.');
    $wrongDoneMessages = implode("\n", array_map(static fn (array $e): string => $e['message'], $resWrongDone->runtimeErrors));
    check(str_contains($wrongDoneMessages, 'does not match active unit'), 'A mismatched unit:done is reported.');

    $poolDoneActive = new WorkerPool(
        $faultDir,
        dirname(__DIR__, 2) . '/bin/kaly-tests',
        null,
        null,
        new RunContext('run-done-active', 'default', 1),
        10,
        static fn (int $workerId, string $workerDir): array => [PHP_BINARY, $hardeningWorker, $workerDir, 'done-while-active'],
    );
    $resDoneActive = $poolDoneActive->run([$protocolPlan]);
    checkSame(1, $resDoneActive->exitCode(), 'worker:done with an active unit fails the run.');
    $doneActiveMessages = implode("\n", array_map(static fn (array $e): string => $e['message'], $resDoneActive->runtimeErrors));
    check(str_contains($doneActiveMessages, 'still active'), 'worker:done with an active unit is reported.');
    checkSame(2, count($resDoneActive->results), 'The active unit is synthesized when worker:done arrives early.');
    checkSame(TestStatus::Error, $resDoneActive->results[0]->status, 'The first active case is synthesized as Error.');
    checkSame(TestStatus::Error, $resDoneActive->results[1]->status, 'The second active case is synthesized as Error.');

    // 4e. Worker inactivity timeout
    $hungWorker = putFile($faultDir, 'fake-hang.php', <<<'PHP'
<?php
$workerDir = $argv[1];
$job = json_decode((string) file_get_contents($workerDir . '/job.json'), true);
$events = $workerDir . '/events.ndjson';
file_put_contents($events, json_encode(['v' => 1, 'type' => 'hello', 'workerId' => $job['workerId'], 'pid' => getmypid()]) . "\n", FILE_APPEND | LOCK_EX);
sleep(30);
PHP);

    $poolTimeout = new WorkerPool(
        $faultDir,
        dirname(__DIR__, 2) . '/bin/kaly-tests',
        null,
        null,
        new RunContext('run-timeout', 'default', 1),
        1,
        static fn (int $workerId, string $workerDir): array => [PHP_BINARY, $hungWorker, $workerDir],
    );
    $resTimeout = $poolTimeout->run([$plans[0]]);
    checkSame(1, $resTimeout->exitCode(), 'Timed-out worker fails the run.');
    checkSame('timed_out', $resTimeout->workers[0]['status'], 'Worker summary records timed_out status.');
    checkSame(TestStatus::Error, $resTimeout->results[0]->status, 'Timed-out case is synthesized as Error.');
    check(str_contains($resTimeout->results[0]->message, 'timed out'), 'Timeout error explains the watchdog timeout.');
    $timeoutPid = $resTimeout->workers[0]['pid'];
    check($timeoutPid > 0, 'Timed-out worker reports its pid.');
    check(waitForProcessExit($timeoutPid, 3000), 'Timed-out worker process is gone and leaves no orphan.');

    // 4f. A terminated supervisor must not leave an orphan worker behind
    $orphanDir = makeTempDir('kaly-parallel-orphan');
    $tempDirs[] = $orphanDir;
    putFile($orphanDir, 'tests/slow.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('slow case records its worker pid', function (): void {
        file_put_contents(dirname(__DIR__) . '/worker.pid', (string) getmypid());
        sleep(2);
        expect(true)->toBeTrue();
    }),
];
PHP);
    $orphanOut = tempnam(sys_get_temp_dir(), 'kaly-orphan-out-');
    $orphanErr = tempnam(sys_get_temp_dir(), 'kaly-orphan-err-');
    $orphanPipes = [];
    $orphanProcess = proc_open(
        [PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests', '--workers=2', '--worker-timeout=0'],
        [0 => ['pipe', 'r'], 1 => ['file', $orphanOut, 'w'], 2 => ['file', $orphanErr, 'w']],
        $orphanPipes,
        $orphanDir,
    );
    check(is_resource($orphanProcess), 'The orphan-check supervisor starts.');
    fclose($orphanPipes[0]);

    $workerPid = 0;
    $pidFile = $orphanDir . '/worker.pid';
    $pidDeadline = microtime(true) + 10;

    while (microtime(true) < $pidDeadline) {
        clearstatcache(true, $pidFile);

        if (is_file($pidFile)) {
            $workerPid = (int) file_get_contents($pidFile);

            if ($workerPid > 0) {
                break;
            }
        }

        usleep(20_000);
    }

    $workerStarted = $workerPid > 0 && isProcessAlive($workerPid);

    if (!$workerStarted) {
        proc_terminate($orphanProcess);
        proc_close($orphanProcess);
        removeFile($orphanOut);
        removeFile($orphanErr);
    }

    check($workerPid > 0, 'The slow worker records its pid.');
    check($workerStarted, 'The slow worker is running before the supervisor is terminated.');
    proc_terminate($orphanProcess);
    $workerExited = waitForProcessExit($workerPid, 10_000);

    if (!$workerExited) {
        killProcess($workerPid);
    }

    check($workerExited, 'A terminated supervisor leaves no orphan worker process.');
    proc_close($orphanProcess);
    removeFile($orphanOut);
    removeFile($orphanErr);

    // -----------------------------------------------------------------------
    // 5. Worker cleanup error after green cases invalidates the current run
    // -----------------------------------------------------------------------
    $cleanupDir = makeTempDir('kaly-parallel-cleanup');
    $tempDirs[] = $cleanupDir;

    putFile($cleanupDir, 'tests/resources.php', <<<'PHP'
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
PHP);

    putFile($cleanupDir, 'tests/one.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('passes before worker teardown fails', function (ExplodingWorkerResource $res): void {
        expect($res)->toBeInstanceOf(ExplodingWorkerResource::class);
    }),
];
PHP);

    putFile($cleanupDir, 'tests/two.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('pure test passes', fn () => expect(true)->toBeTrue()),
];
PHP);

    $cleanupRun = runCli($cleanupDir, ['--workers=2']);
    checkSame(1, $cleanupRun['exit'], 'Worker cleanup failure after green cases exits 1.');
    check(str_contains($cleanupRun['stdout'], 'worker teardown boom'), 'Worker cleanup error is reported.');

    // -----------------------------------------------------------------------
    // 6. Concurrent runs isolation proof using RunContext + WorkerContext
    // -----------------------------------------------------------------------
    $isoDir = makeTempDir('kaly-parallel-isolation');
    $tempDirs[] = $isoDir;
    $dbDir = $isoDir . '/dbs';
    mkdir($dbDir, 0o777, true);

    putFile($isoDir, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;

final class IsolatedStore
{
    public function __construct(public readonly string $file) {}
}

return ResourceDefinitions::create()->factory(
    IsolatedStore::class,
    static function (WorkerContext $context): IsolatedStore {
        $file = __DIR__ . '/../dbs/' . $context->run->id . '_w' . $context->id . '.dat';
        file_put_contents($file, '');

        return new IsolatedStore($file);
    },
    static function (IsolatedStore $store): void {
        if (is_file($store->file)) {
            unlink($store->file);
        }
    },
    Scope::Worker,
);
PHP);

    for ($i = 1; $i <= 4; $i++) {
        putFile($isoDir, 'tests/unit' . $i . '.test.php', sprintf(<<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('unit %d isolates writes', function (IsolatedStore $store): void {
        $token = 'unit-%d-' . getmypid();
        file_put_contents($store->file, $token);
        usleep(10000);
        expect(file_get_contents($store->file))->toBe($token);
    }),
];
PHP, $i, $i));
    }

    $bin = dirname(__DIR__, 2) . '/bin/kaly-tests';
    $json1 = $isoDir . '/run1.json';
    $json2 = $isoDir . '/run2.json';
    $pipes1 = [];
    $pipes2 = [];
    $proc1 = proc_open(
        [PHP_BINARY, $bin, '--workers=2', '--json=' . $json1],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes1,
        $isoDir,
    );
    $proc2 = proc_open(
        [PHP_BINARY, $bin, '--workers=2', '--json=' . $json2],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes2,
        $isoDir,
    );

    check(is_resource($proc1) && is_resource($proc2), 'Two concurrent parallel runs started.');
    fclose($pipes1[0]);
    fclose($pipes2[0]);
    stream_get_contents($pipes1[1]);
    stream_get_contents($pipes1[2]);
    stream_get_contents($pipes2[1]);
    stream_get_contents($pipes2[2]);
    fclose($pipes1[1]);
    fclose($pipes1[2]);
    fclose($pipes2[1]);
    fclose($pipes2[2]);
    $exit1 = proc_close($proc1);
    $exit2 = proc_close($proc2);

    checkSame(0, $exit1, 'First concurrent --workers=2 run succeeds.');
    checkSame(0, $exit2, 'Second concurrent --workers=2 run succeeds.');

    $isoDoc1 = json_decode((string) file_get_contents($json1), true, 512, JSON_THROW_ON_ERROR);
    $isoDoc2 = json_decode((string) file_get_contents($json2), true, 512, JSON_THROW_ON_ERROR);
    check($isoDoc1['runId'] !== $isoDoc2['runId'], 'Concurrent runs have distinct RunContext IDs.');
    checkSame([], glob($dbDir . '/*.dat') ?: [], 'Cooperative worker cleanup removed all isolated store files.');

    // Verify no kaly-tests-run-* IPC temp directories leaked from our runs
    $leaked = glob(rtrim(sys_get_temp_dir(), '/\\') . '/kaly-tests-run-run-*') ?: [];
    checkSame([], $leaked, 'Supervisor cleaned up all IPC temp directories.');

    // -----------------------------------------------------------------------
    // 7. --workers=2 works together with --changed in a real Git repo
    // -----------------------------------------------------------------------
    $gitDir = makeTempDir('kaly-parallel-changed');
    $tempDirs[] = $gitDir;

    putFile($gitDir, 'src/Alpha/Service.php', "<?php\nfinal class AlphaService {}\n");
    putFile($gitDir, 'src/Beta/Service.php', "<?php\nfinal class BetaService {}\n");
    putFile($gitDir, 'tests/Alpha/Service.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;
return [
    test('alpha ok', fn () => expect(1)->toBe(1)),
];
PHP);
    putFile($gitDir, 'tests/Beta/Service.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;
return [
    test('beta ok', fn () => expect(2)->toBe(2)),
];
PHP);

    $gitCommands = [
        ['git', 'init'],
        ['git', 'config', 'user.email', 'test@example.com'],
        ['git', 'config', 'user.name', 'Test'],
        ['git', 'add', '.'],
        ['git', 'commit', '-m', 'init'],
    ];

    foreach ($gitCommands as $cmd) {
        $gp = [];
        $gproc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $gp, $gitDir);
        check(is_resource($gproc), 'Git command started.');
        fclose($gp[0]);
        stream_get_contents($gp[1]);
        stream_get_contents($gp[2]);
        fclose($gp[1]);
        fclose($gp[2]);
        checkSame(0, proc_close($gproc), 'Git setup command succeeded: ' . implode(' ', $cmd));
    }

    putFile($gitDir, 'src/Alpha/Service.php', "<?php\nfinal class AlphaService { public int \$v = 2; }\n");
    $changedJson = $gitDir . '/changed.json';
    $changedRun = runCli($gitDir, ['--changed', '--workers=2', '--json=' . $changedJson]);
    checkSame(0, $changedRun['exit'], '--changed --workers=2 exits 0.');
    $changedDoc = json_decode((string) file_get_contents($changedJson), true, 512, JSON_THROW_ON_ERROR);
    checkSame(2, $changedDoc['workerCount'], '--changed --workers=2 records workerCount=2.');
    checkSame(
        ['tests/Alpha/Service.test.php::alpha ok'],
        array_map(static fn (array $c): string => $c['id'], $changedDoc['tests']),
        '--changed --workers=2 runs only the affected test file.',
    );

    removeTree($gitDir);
    check(!is_dir($gitDir), 'removeTree deletes read-only .git objects without leaking temp directories.');

    // -------------------------------------------------------------------------
    // 14. Non-UTF-8 / XML-forbidden failure messages and no_tests_found JUnit
    // -------------------------------------------------------------------------
    $utf8Dir = makeTempDir('utf8-');
    $tempDirs[] = $utf8Dir;
    putFile($utf8Dir, 'tests/badbytes.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;
return [
    test('fails with binary and fffe', function (): void {
        throw new RuntimeException("prefix-\xFF\xFE-mid-\u{FFFE}-suffix");
    }),
    test('still runs after bad bytes', fn () => expect(true)->toBe(true)),
];
PHP);
    $utf8Junit = $utf8Dir . '/junit.xml';
    $utf8Json = $utf8Dir . '/report.json';
    $utf8Events = $utf8Dir . '/events.ndjson';
    $utf8Run = runCli($utf8Dir, ['--workers=2', '--junit=' . $utf8Junit, '--json=' . $utf8Json, '--events=' . $utf8Events]);
    checkSame(1, $utf8Run['exit'], 'Parallel run with non-UTF-8 failure exits 1.');
    $utf8XmlRaw = (string) file_get_contents($utf8Junit);
    $utf8Xml = simplexml_load_string($utf8XmlRaw);
    check($utf8Xml !== false, 'JUnit XML remains valid with invalid UTF-8 and U+FFFE in messages.');
    check(str_contains($utf8XmlRaw, 'prefix-') && str_contains($utf8XmlRaw, '-suffix'), 'Non-UTF-8 message is preserved instead of disappearing.');
    checkSame('2', (string) $utf8Xml['tests'], 'Subsequent test in same file still ran after non-UTF-8 failure.');
    checkSame('1', (string) $utf8Xml['errors'], 'Exactly one error recorded in JUnit.');
    $utf8Document = readJson($utf8Json);
    checkSame(2, count($utf8Document['tests'] ?? []), 'JSON remains decodable with invalid UTF-8 in a failure message.');
    $invalidEventLines = 0;
    foreach (file($utf8Events, FILE_IGNORE_NEW_LINES) ?: [] as $eventLine) {
        if (!is_array(json_decode($eventLine, true))) {
            $invalidEventLines++;
        }
    }
    checkSame(0, $invalidEventLines, 'Every NDJSON event remains decodable with invalid UTF-8 in a failure message.');

    $emptyDir = makeTempDir('empty-');
    $tempDirs[] = $emptyDir;
    mkdir($emptyDir . '/tests', 0o777, true);
    $emptyJunit = $emptyDir . '/empty-junit.xml';
    $emptyRun = runCli($emptyDir, ['--junit=' . $emptyJunit]);
    checkSame(1, $emptyRun['exit'], 'no_tests_found exits 1.');
    $emptyXml = simplexml_load_string((string) file_get_contents($emptyJunit));
    check($emptyXml !== false, 'no_tests_found writes valid JUnit XML.');
    checkSame('1', (string) $emptyXml['errors'], 'no_tests_found records errors=1 in JUnit XML.');

    // -------------------------------------------------------------------------
    // 15. Definition-level units, per-file worker cache, datasets, and crash
    // -------------------------------------------------------------------------
    $splitDir = makeTempDir('split-');
    $tempDirs[] = $splitDir;
    $loadLog = $splitDir . '/loads.log';
    $resourceLog = $splitDir . '/resources.log';
    putFile($splitDir, 'tests/resources.php', sprintf(<<<'PHP'
<?php
declare(strict_types=1);
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;

final class SplitWorkerResource
{
    public function __construct(public readonly int $workerId) {}
}

$logFile = %s;

return ResourceDefinitions::create()
    ->factory(
        SplitWorkerResource::class,
        static function (WorkerContext $context) use ($logFile): SplitWorkerResource {
            file_put_contents($logFile, 'acquire:' . $context->id . "\n", FILE_APPEND | LOCK_EX);

            return new SplitWorkerResource($context->id);
        },
        static function (SplitWorkerResource $resource) use ($logFile): void {
            file_put_contents($logFile, 'release:' . $resource->workerId . "\n", FILE_APPEND | LOCK_EX);
        },
        Scope::Worker,
    );
PHP, var_export($resourceLog, true)));

    $splitCasesCode = [];

    for ($i = 1; $i <= 32; $i++) {
        $splitCasesCode[] = sprintf(
            "    test('case %02d', function (SplitWorkerResource \$res): void { kaly_cache_guard_wait_for_second_worker(); usleep(8_000); expect(kaly_cache_guard_helper())->toBe(42); expect(\$res->workerId > 0)->toBeTrue(); }),",
            $i,
        );
    }

    putFile($splitDir, 'tests/single.test.php', sprintf(<<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

const KALY_SPLIT_LOAD_LOG = %s;
const KALY_SPLIT_RESOURCE_LOG = %s;

function kaly_cache_guard_helper(): int
{
    return 42;
}

// Keep the first ready worker from consuming every batch before a second worker acquires its resource.
function kaly_cache_guard_wait_for_second_worker(): void
{
    static $timedOut = false;

    if ($timedOut) {
        return;
    }

    $deadline = microtime(true) + 5.0;

    while (microtime(true) < $deadline) {
        $contents = is_file(KALY_SPLIT_RESOURCE_LOG) ? (string) file_get_contents(KALY_SPLIT_RESOURCE_LOG) : '';
        preg_match_all('/^acquire:(\d+)$/m', $contents, $matches);
        $workerIds = array_unique($matches[1]);

        if (count($workerIds) >= 2) {
            return;
        }

        usleep(1_000);
    }

    $timedOut = true;
}

file_put_contents(KALY_SPLIT_LOAD_LOG, (string) getmypid() . "\n", FILE_APPEND | LOCK_EX);

return [
%s
];
PHP, var_export($loadLog, true), var_export($resourceLog, true), implode("\n", $splitCasesCode)));

    $splitJson = $splitDir . '/split.json';
    $splitRun = runCli($splitDir, ['--workers=2', '--json=' . $splitJson]);
    checkSame(0, $splitRun['exit'], 'Single file with 32 definitions and top-level named function passes under --workers=2.');
    $splitDoc = json_decode((string) file_get_contents($splitJson), true, 512, JSON_THROW_ON_ERROR);
    checkSame(32, count($splitDoc['tests']), 'All 32 cases in single split file ran.');

    $splitWorkerIds = array_values(array_unique(array_map(
        static fn (array $c): int => (int) $c['workerId'],
        $splitDoc['tests'],
    )));
    check(count($splitWorkerIds) >= 2, 'Single file with 32 definitions is split across at least 2 workers.');

    $loadPids = array_values(array_filter(explode("\n", trim((string) file_get_contents($loadLog)))));
    $workerPids = array_map(static fn (array $w): string => (string) $w['pid'], $splitDoc['workers']);
    $workerLoadCounts = [];

    foreach ($loadPids as $pidLine) {
        if (in_array($pidLine, $workerPids, true)) {
            $workerLoadCounts[$pidLine] = ($workerLoadCounts[$pidLine] ?? 0) + 1;
        }
    }

    check(count($workerLoadCounts) >= 2, 'Each participating worker loaded the split file.');

    foreach ($workerLoadCounts as $pidKey => $loadCount) {
        checkSame(1, $loadCount, 'Worker process ' . $pidKey . ' required the split file exactly once (per-file cache).');
    }

    $resourceLines = array_values(array_filter(explode("\n", trim((string) file_get_contents($resourceLog)))));
    $acquires = [];
    $releases = [];

    foreach ($resourceLines as $line) {
        if (str_starts_with($line, 'acquire:')) {
            $wid = (int) substr($line, 8);
            $acquires[$wid] = ($acquires[$wid] ?? 0) + 1;
        } elseif (str_starts_with($line, 'release:')) {
            $wid = (int) substr($line, 8);
            $releases[$wid] = ($releases[$wid] ?? 0) + 1;
        }
    }

    foreach ($splitWorkerIds as $wid) {
        checkSame(1, $acquires[$wid] ?? 0, 'Worker #' . $wid . ' acquired SplitWorkerResource exactly once.');
        checkSame(1, $releases[$wid] ?? 0, 'Worker #' . $wid . ' released SplitWorkerResource exactly once.');
    }

    // 15b. Dataset grouping (internal strategy) & filtered dataset reconstruction
    $datasetDir = makeTempDir('dataset-');
    $tempDirs[] = $datasetDir;
    putFile($datasetDir, 'tests/grouped.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('lead one', function (): void { usleep(15_000); expect(1)->toBe(1); }),
    test('lead two', function (): void { usleep(15_000); expect(2)->toBe(2); }),
    test('rows', function (int $v): void { usleep(10_000); expect($v > 0)->toBeTrue(); })
        ->withNamed('r1', ['v' => 1])
        ->withNamed('r2', ['v' => 2])
        ->withNamed('r3', ['v' => 3])
        ->withNamed('r4', ['v' => 4])
        ->withNamed('r5', ['v' => 5])
        ->withNamed('r6', ['v' => 6]),
    test('tail one', function (): void { usleep(15_000); expect(3)->toBe(3); }),
    test('tail two', function (): void { usleep(15_000); expect(4)->toBe(4); }),
];
PHP);
    $dsJson = $datasetDir . '/ds.json';
    $dsRun = runCli($datasetDir, ['--workers=2', '--json=' . $dsJson]);
    checkSame(0, $dsRun['exit'], 'Dataset file passes under --workers=2.');
    $dsDoc = json_decode((string) file_get_contents($dsJson), true, 512, JSON_THROW_ON_ERROR);
    $rowWorkers = [];

    foreach ($dsDoc['tests'] as $case) {
        if (str_contains((string) $case['id'], '::rows::')) {
            $rowWorkers[(int) $case['workerId']] = true;
        }
    }

    checkSame(1, count($rowWorkers), 'All 6 dataset rows of one definition execute in the same worker unit.');

    $filterSeqJson = $datasetDir . '/filter-seq.json';
    $filterParJson = $datasetDir . '/filter-par.json';
    $filterSeq = runCli($datasetDir, ['--workers=1', '--filter=::rows::r3', '--json=' . $filterSeqJson]);
    $filterPar = runCli($datasetDir, ['--workers=2', '--filter=::rows::r3', '--json=' . $filterParJson]);
    checkSame(0, $filterSeq['exit'], 'Filtered dataset sequential run exits 0.');
    checkSame(0, $filterPar['exit'], 'Filtered dataset parallel run exits 0.');
    $filterSeqDoc = json_decode((string) file_get_contents($filterSeqJson), true, 512, JSON_THROW_ON_ERROR);
    $filterParDoc = json_decode((string) file_get_contents($filterParJson), true, 512, JSON_THROW_ON_ERROR);
    checkSame(
        array_map(static fn (array $c): array => ['id' => $c['id'], 'status' => $c['status']], $filterSeqDoc['tests']),
        array_map(static fn (array $c): array => ['id' => $c['id'], 'status' => $c['status']], $filterParDoc['tests']),
        'Filtered dataset reconstruction matches sequential output exactly.',
    );
    checkSame(1, count($filterParDoc['tests']), 'Filtered dataset parallel run executes only the 1 matching row.');

    // 15c. Mid-unit crash on a split single file: other units of same file still complete
    $crashSplitDir = makeTempDir('crash-split-');
    $tempDirs[] = $crashSplitDir;
    $crashCases = [];

    for ($i = 1; $i <= 16; $i++) {
        if ($i === 6) {
            $crashCases[] = "    test('case 06', function (): void { fwrite(STDERR, \"simulated split crash\\n\"); exit(139); }),";
        } else {
            $crashCases[] = sprintf("    test('case %02d', function (): void { usleep(5_000); expect(%d)->toBe(%d); }),", $i, $i, $i);
        }
    }

    putFile($crashSplitDir, 'tests/many.test.php', "<?php\ndeclare(strict_types=1);\nuse function Kaly\\Tests\\expect;\nuse function Kaly\\Tests\\test;\nreturn [\n" . implode("\n", $crashCases) . "\n];\n");
    $crashSplitJson = $crashSplitDir . '/crash.json';
    $crashSplitRun = runCli($crashSplitDir, ['--workers=2', '--json=' . $crashSplitJson]);
    checkSame(1, $crashSplitRun['exit'], 'Mid-unit crash on split single file exits 1.');
    $crashSplitDoc = json_decode((string) file_get_contents($crashSplitJson), true, 512, JSON_THROW_ON_ERROR);
    $crashStatuses = [];

    foreach ($crashSplitDoc['tests'] as $case) {
        $crashStatuses[$case['id']] = $case['status'];
    }

    checkSame('passed', $crashStatuses['tests/many.test.php::case 05'] ?? null, 'Case before crash in crashed unit is preserved as passed.');
    checkSame('error', $crashStatuses['tests/many.test.php::case 06'] ?? null, 'Crashing case becomes Error.');
    checkSame('error', $crashStatuses['tests/many.test.php::case 07'] ?? null, 'Remaining case in crashed unit becomes Error.');
    checkSame('error', $crashStatuses['tests/many.test.php::case 08'] ?? null, 'Last case in crashed unit becomes Error.');
    checkSame('passed', $crashStatuses['tests/many.test.php::case 01'] ?? null, 'Other unit (unit 1) of same split file completed normally.');
    checkSame('passed', $crashStatuses['tests/many.test.php::case 16'] ?? null, 'Remaining units of same split file completed on surviving worker.');

    // 15d. --changed --workers=4 with split file never pulls in excluded files
    $changedSplitDir = makeTempDir('changed-split-');
    $tempDirs[] = $changedSplitDir;
    putFile($changedSplitDir, 'src/Alpha/Service.php', "<?php\nfinal class AlphaSplitService { public int \$v = 1; }\n");
    putFile($changedSplitDir, 'src/Beta/Other.php', "<?php\nfinal class BetaSplitService { public int \$v = 1; }\n");
    $alphaCases = [];

    for ($i = 1; $i <= 12; $i++) {
        $alphaCases[] = sprintf("    test('alpha %02d', fn () => expect(%d)->toBe(%d)),", $i, $i, $i);
    }

    putFile($changedSplitDir, 'tests/Alpha/Service.test.php', "<?php\ndeclare(strict_types=1);\nuse function Kaly\\Tests\\expect;\nuse function Kaly\\Tests\\test;\nreturn [\n" . implode("\n", $alphaCases) . "\n];\n");
    putFile($changedSplitDir, 'tests/Beta/Other.test.php', "<?php\ndeclare(strict_types=1);\nuse function Kaly\\Tests\\expect;\nuse function Kaly\\Tests\\test;\nreturn [\n    test('beta excluded', fn () => expect(1)->toBe(2)),\n];\n");

    foreach ($gitCommands as $cmd) {
        $gp = [];
        $gproc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $gp, $changedSplitDir);
        check(is_resource($gproc), 'Git setup command started for --changed --workers=4.');
        fclose($gp[0]);
        stream_get_contents($gp[1]);
        stream_get_contents($gp[2]);
        fclose($gp[1]);
        fclose($gp[2]);
        checkSame(0, proc_close($gproc), 'Git setup command succeeded for --changed --workers=4.');
    }

    putFile($changedSplitDir, 'src/Alpha/Service.php', "<?php\nfinal class AlphaSplitService { public int \$v = 2; }\n");
    $changedSplitJson = $changedSplitDir . '/changed4.json';
    $changedSplitRun = runCli($changedSplitDir, ['--changed', '--workers=4', '--json=' . $changedSplitJson]);
    checkSame(0, $changedSplitRun['exit'], '--changed --workers=4 on split file exits 0 without running excluded Beta tests.');
    $changedSplitDoc = json_decode((string) file_get_contents($changedSplitJson), true, 512, JSON_THROW_ON_ERROR);
    checkSame(12, count($changedSplitDoc['tests']), '--changed --workers=4 ran all 12 Alpha cases and zero Beta cases.');

    // 15e. Worker-side load failure caches the failure and emits case errors (no protocol violation / missing cases)
    $loadFailDir = makeTempDir('load-fail-cache-');
    $tempDirs[] = $loadFailDir;
    $loadFailLog = $loadFailDir . '/broken-loads.log';
    $brokenCases = [];

    for ($i = 1; $i <= 12; $i++) {
        $brokenCases[] = sprintf("    test('broken %02d', fn () => expect(true)->toBeTrue()),", $i);
    }

    putFile($loadFailDir, 'tests/broken_in_worker.test.php', sprintf(<<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

$argv = $_SERVER['argv'] ?? [];
$inWorker = false;

foreach ($argv as $arg) {
    if (is_string($arg) && str_starts_with($arg, '--worker=')) {
        $inWorker = true;
        break;
    }
}

if ($inWorker) {
    file_put_contents(%s, getmypid() . "\n", FILE_APPEND | LOCK_EX);
    throw new RuntimeException('worker load boom');
}

return [
%s
];
PHP, var_export($loadFailLog, true), implode("\n", $brokenCases)));

    putFile($loadFailDir, 'tests/healthy.test.php', <<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('healthy 01', fn () => expect(1)->toBe(1)),
    test('healthy 02', fn () => expect(2)->toBe(2)),
    test('healthy 03', fn () => expect(3)->toBe(3)),
    test('healthy 04', fn () => expect(4)->toBe(4)),
];
PHP);

    $loadFailJson = $loadFailDir . '/load-fail.json';
    $loadFailRun = runCli($loadFailDir, ['--workers=2', '--json=' . $loadFailJson]);
    checkSame(1, $loadFailRun['exit'], 'Worker-side file load failure exits 1.');
    $loadFailDoc = json_decode((string) file_get_contents($loadFailJson), true, 512, JSON_THROW_ON_ERROR);
    checkSame(16, count($loadFailDoc['tests']), 'All 16 cases (12 errored + 4 healthy) are accounted for in results.');
    checkSame(12, $loadFailDoc['totals']['error'], 'All 12 cases from the failed file are recorded as errors.');
    checkSame(4, $loadFailDoc['totals']['passed'], 'Healthy file cases still pass on the same workers.');
    checkSame([], $loadFailDoc['missing'] ?? [], 'No cases are left missing after a cached worker load failure.');
    checkSame([], $loadFailDoc['runtimeErrors'] ?? [], 'No spurious protocol-violation runtime error is emitted on load failure.');

    foreach ($loadFailDoc['tests'] as $case) {
        if (str_starts_with($case['id'], 'tests/broken_in_worker.test.php::')) {
            checkSame('error', $case['status'], 'Failed file case ' . $case['id'] . ' has status error.');
            check(
                str_contains((string) ($case['message'] ?? ''), 'worker load boom'),
                'Failed file case ' . $case['id'] . ' carries the load failure message.',
            );
        }
    }

    $brokenLoadPids = array_values(array_filter(
        explode("\n", trim((string) file_get_contents($loadFailLog))),
        static fn (string $line): bool => $line !== '',
    ));
    check(count($brokenLoadPids) >= 1, 'At least one worker attempted to load the failing file.');
    checkSame(
        count(array_unique($brokenLoadPids)),
        count($brokenLoadPids),
        'Failed file load is cached per worker: no worker required the failing file more than once.',
    );

    // 15f. Worker-side PlanningResult::$errors are cached alongside valid plans without blocking valid definitions
    $planErrDir = makeTempDir('plan-err-cache-');
    $tempDirs[] = $planErrDir;
    $planErrLog = $planErrDir . '/plan-err-loads.log';

    putFile($planErrDir, 'tests/mixed_planning.test.php', sprintf(<<<'PHP'
<?php
declare(strict_types=1);
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

$argv = $_SERVER['argv'] ?? [];
$inWorker = false;

foreach ($argv as $arg) {
    if (is_string($arg) && str_starts_with($arg, '--worker=')) {
        $inWorker = true;
        break;
    }
}

if ($inWorker) {
    file_put_contents(%s, getmypid() . "\n", FILE_APPEND | LOCK_EX);
}

$workerOnlyBad = $inWorker
    ? test('worker bad plan', static function (\ArrayObject $missing): void {
        expect($missing)->toBeInstanceOf(\ArrayObject::class);
    })
    : test('worker bad plan', static fn () => expect(true)->toBeTrue());

return [
    test('valid 01', fn () => expect(1)->toBe(1)),
    test('valid 02', fn () => expect(2)->toBe(2)),
    test('valid 03', fn () => expect(3)->toBe(3)),
    test('valid 04', fn () => expect(4)->toBe(4)),
    $workerOnlyBad,
    test('valid 05', fn () => expect(5)->toBe(5)),
    test('valid 06', fn () => expect(6)->toBe(6)),
    test('valid 07', fn () => expect(7)->toBe(7)),
    test('valid 08', fn () => expect(8)->toBe(8)),
    test('supervisor bad plan', static function (\SplObjectStorage $missing): void {
        expect($missing)->toBeInstanceOf(\SplObjectStorage::class);
    }),
];
PHP, var_export($planErrLog, true)));

    $planErrJson = $planErrDir . '/plan-err.json';
    $planErrRun = runCli($planErrDir, ['--workers=2', '--json=' . $planErrJson]);
    checkSame(1, $planErrRun['exit'], 'Mixed file with worker-side and supervisor-side planning errors exits 1.');
    $planErrDoc = json_decode((string) file_get_contents($planErrJson), true, 512, JSON_THROW_ON_ERROR);
    checkSame(8, $planErrDoc['totals']['passed'], 'All 8 valid definitions in the same file still pass.');
    checkSame(1, $planErrDoc['totals']['error'], 'The worker-only planning error is reported as a case error.');
    checkSame([], $planErrDoc['missing'] ?? [], 'No cases are left missing when a cached planning error explains reconstruction failure.');
    checkSame([], $planErrDoc['runtimeErrors'] ?? [], 'No spurious runtime error is emitted for cached planning errors.');
    checkSame(1, count($planErrDoc['planningErrors'] ?? []), 'Supervisor-known planning error is reported once without worker duplication.');

    $workerBadCase = null;

    foreach ($planErrDoc['tests'] as $case) {
        if ($case['id'] === 'tests/mixed_planning.test.php::worker bad plan') {
            $workerBadCase = $case;
            break;
        }
    }

    check($workerBadCase !== null, 'Worker-only planning error case is present in JSON results.');
    checkSame('error', $workerBadCase['status'] ?? null, 'Worker-only planning error case has status error.');
    check(
        str_contains((string) ($workerBadCase['message'] ?? ''), 'not a registered resource'),
        'Worker-only planning error preserves the real Planner diagnostic message.',
    );

    $planErrLoadPids = array_values(array_filter(
        explode("\n", trim((string) file_get_contents($planErrLog))),
        static fn (string $line): bool => $line !== '',
    ));
    check(count($planErrLoadPids) >= 1, 'At least one worker loaded the mixed planning file.');
    checkSame(
        count(array_unique($planErrLoadPids)),
        count($planErrLoadPids),
        'Mixed planning file is cached per worker: no worker required it more than once.',
    );

    completeContractHarness('parallel');
} finally {
    $leaked = [];

    foreach ($tempDirs as $dir) {
        if (!removeTree($dir)) {
            $leaked[] = $dir;
        }
    }

    if ($leaked !== []) {
        fwrite(STDERR, 'FAIL: Could not remove temporary directories: ' . implode(', ', $leaked) . "\n");
        exit(1);
    }
}
