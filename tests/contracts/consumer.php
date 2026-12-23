<?php

declare(strict_types=1);

/**
 * Clean consumer installation probe.
 *
 * Installs the package through a Composer path repository into an empty
 * project and proves that functional tests, class-based tests, resource
 * factories, worker lifetimes and parallel execution all work without
 * kaly-di or psr/container installed. This harness does not use the runner
 * to judge the runner: it inspects the installed tree and the CLI output.
 */

require __DIR__ . '/Harness.php';

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if ($expectedAssertions !== false && (string) ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: zend.assertions mismatch in consumer harness.' . "\n");
    exit(1);
}

echo 'Consumer contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

$root = dirname(__DIR__, 2);
$consumer = makeTempDir('kaly-consumer');
$rootPath = str_replace('\\', '/', $root);

putFile($consumer, 'composer.json', json_encode([
    'name' => 'probe/consumer',
    'require-dev' => ['lekoala/kaly-tests' => '*'],
    'minimum-stability' => 'dev',
    'prefer-stable' => true,
    'repositories' => [
        ['type' => 'path', 'url' => $rootPath, 'options' => ['symlink' => true]],
    ],
    'config' => ['allow-plugins' => false],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '');

// On Windows composer is a batch shim, which proc_open can only resolve
// through the shell (string command); elsewhere the array form is safer.
$composerCommand = PHP_OS_FAMILY === 'Windows'
    ? 'composer install --no-interaction --quiet'
    : ['composer', 'install', '--no-interaction', '--quiet'];
$install = runProcess($composerCommand, $consumer);
checkSame(0, $install['exit'], 'Consumer installation succeeds with a path repository: ' . $install['stderr']);

if ($install['exit'] === 0) {
    check(!is_dir($consumer . '/vendor/lekoala/kaly-di'), 'The installed consumer has no kaly-di package.');
    check(!is_dir($consumer . '/vendor/psr/container'), 'The installed consumer has no psr/container package.');
    check(is_file($consumer . '/vendor/lekoala/kaly-tests/bin/kaly-tests'), 'The runner binary is installed in the consumer.');

    putFile($consumer, 'tests/resources.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use Kaly\Tests\Resource\ResourceDefinitions;
        use Kaly\Tests\Resource\Scope;
        use Kaly\Tests\Resource\WorkerContext;

        final class ConsumerClock
        {
        }

        final class ConsumerRepository
        {
            public function __construct(public readonly ConsumerClock $clock)
            {
            }
        }

        final class ConsumerWorkerState
        {
            public function __construct(public readonly WorkerContext $worker)
            {
            }
        }

        return ResourceDefinitions::create()
            ->factory(ConsumerClock::class, static fn (): ConsumerClock => new ConsumerClock())
            ->factory(ConsumerRepository::class, static fn (ConsumerClock $clock): ConsumerRepository => new ConsumerRepository($clock))
            ->factory(ConsumerWorkerState::class, static function (WorkerContext $worker): ConsumerWorkerState {
                file_put_contents(
                    dirname(__DIR__) . '/worker-acquisitions.txt',
                    'worker ' . $worker->id . "\n",
                    FILE_APPEND,
                );

                return new ConsumerWorkerState($worker);
            }, scope: Scope::Worker);
        PHP);

    putFile($consumer, 'tests/functional.test.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use function Kaly\Tests\expect;
        use function Kaly\Tests\test;

        return [
            test('a chained factory resolves transitively', function (ConsumerRepository $repository): void {
                expect($repository->clock)->toBeInstanceOf(ConsumerClock::class);
            }),
        ];
        PHP);

    putFile($consumer, 'tests/ConsumerObjectTest.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use Kaly\Tests\Test;

        use function Kaly\Tests\expect;

        final class ConsumerObjectTest
        {
            #[Test]
            public function attributedMethodRuns(ConsumerWorkerState $state): void
            {
                expect($state->worker->id)->toBeGreaterThan(0);
            }

            #[Test]
            public function workerLifetimeIsShared(ConsumerWorkerState $state): void
            {
                expect($state->worker->pid)->toBeGreaterThan(0);
            }
        }
        PHP);

    $acquisitionsFile = $consumer . '/worker-acquisitions.txt';
    $run = runProcess([PHP_BINARY, 'vendor/bin/kaly-tests', '--tests=tests'], $consumer);
    checkSame(0, $run['exit'], 'A dependency-free consumer run passes: ' . $run['stderr'] . $run['stdout']);
    check(str_contains($run['stdout'], 'functional.test.php::a chained factory resolves transitively'), 'The consumer executes a functional test with chained factories.');
    check(str_contains($run['stdout'], "ConsumerObjectTest\n✓ PASSED  attributedMethodRuns"), 'The consumer executes an attribute-only class test.');

    $acquisitions = is_file($acquisitionsFile) ? count(array_filter(explode("\n", (string) file_get_contents($acquisitionsFile)))) : 0;
    checkSame(1, $acquisitions, 'Two worker-state-consuming cases share exactly one acquisition in the single worker.');

    if (is_file($acquisitionsFile)) {
        unlink($acquisitionsFile);
    }
    $parallel = runProcess([PHP_BINARY, 'vendor/bin/kaly-tests', '--tests=tests', '--workers=2'], $consumer);
    checkSame(0, $parallel['exit'], 'A dependency-free consumer parallel run passes: ' . $parallel['stderr'] . $parallel['stdout']);
    check(str_contains($parallel['stdout'], "\nOK  3 tests, "), 'All three consumer tests pass in parallel.');

    $parallelAcquisitions = is_file($acquisitionsFile) ? count(array_filter(explode("\n", (string) file_get_contents($acquisitionsFile)))) : 0;
    check($parallelAcquisitions >= 1 && $parallelAcquisitions <= 2, 'Parallel acquisition count stays within the worker count (got ' . $parallelAcquisitions . ').');
}

completeContractHarness('consumer');
