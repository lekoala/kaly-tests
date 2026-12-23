<?php

declare(strict_types=1);

namespace Kaly\Tests\Contracts\Engine;

use RuntimeException;
use Kaly\Tests\Definition\Discovery;
use Kaly\Tests\Definition\DiscoveryError;
use Kaly\Tests\Examples\PostgresConnection;
use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Execution\Runner;
use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Execution\TestStatus;
use Kaly\Tests\Planning\Planner;
use Kaly\Tests\Planning\PlanningResult;
use Kaly\Tests\Reporting\JsonReporter;
use Kaly\Tests\Reporting\TextReporter;
use Kaly\Tests\Resource\ResourceContainer;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\ResourceException;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Runtime;
use Kaly\Tests\Smoke\AssertingResource;
use Kaly\Tests\Smoke\BrokenWorker;
use Kaly\Tests\Smoke\BrokenWorkerOnCleanup;
use Kaly\Tests\Smoke\CleanupFailing;
use Kaly\Tests\Smoke\CycleA;
use Kaly\Tests\Smoke\CycleB;
use Kaly\Tests\Smoke\Defaulted;
use Kaly\Tests\Smoke\Dependent;
use Kaly\Tests\Smoke\FailingResource;
use Kaly\Tests\Smoke\PerCaseResource;
use Kaly\Tests\Smoke\SkippingResource;
use Kaly\Tests\Smoke\SmokeState;
use Kaly\Tests\Smoke\Tracked;
use Kaly\Tests\Smoke\WorkerCleanupFailing;
use Kaly\Tests\Smoke\WorkerDependent;
use Kaly\Tests\Smoke\WorkerNeedsTest;
use Kaly\Tests\Smoke\WorkerResource;
use Kaly\Tests\Smoke\WrongTypeResource;

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if (is_string($expectedAssertions) && ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: expected zend.assertions=' . $expectedAssertions . ', got ' . ini_get('zend.assertions') . "\n");

    exit(1);
}

echo 'Engine contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Harness.php';
require __DIR__ . '/Support.php';

register_shutdown_function(static function (): void {
    foreach (SmokeState::$fixtures as $directory) {
        removePath($directory);
    }
});

function fixture(string $code, string $filename = 'test.test.php'): string
{
    $directory = sys_get_temp_dir() . '/kaly-tests-smoke-' . bin2hex(random_bytes(6));

    if (!mkdir($directory, 0o777, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create fixture directory: ' . $directory);
    }

    file_put_contents(
        $directory . '/' . $filename,
        "<?php\ndeclare(strict_types=1);\n\n" . $code . "\n",
    );

    SmokeState::$fixtures[] = $directory;

    return $directory;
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

function expectDiscoveryError(string $code, string $needle, string $filename = 'test.test.php'): void
{
    $directory = fixture($code, $filename);

    try {
        (new Discovery())->discover([$directory], $directory);
        check(false, 'Expected a discovery error containing "' . $needle . '".');
    } catch (DiscoveryError $exception) {
        check(str_contains($exception->getMessage(), $needle), 'Discovery error should contain "' . $needle . '", got: ' . $exception->getMessage());
    }
}

function resources(): ResourceDefinitions
{
    return ResourceDefinitions::create()
        ->factory(
            Tracked::class,
            static fn (): Tracked => Tracked::create(),
            static fn (Tracked $tracked) => $tracked->release(),
        )
        ->factory(
            Dependent::class,
            static fn (Tracked $tracked): Dependent => new Dependent($tracked),
            static fn (Dependent $dependent) => $dependent->release(),
        )
        ->factory(FailingResource::class, static fn (): FailingResource => new FailingResource())
        ->factory(Defaulted::class, static fn (): Defaulted => new Defaulted())
        ->factory(
            CleanupFailing::class,
            static fn (): CleanupFailing => new CleanupFailing(),
            static fn (CleanupFailing $resource) => $resource->release(),
        )
        ->factory(CycleA::class, static fn (CycleB $b): CycleA => new CycleA($b))
        ->factory(CycleB::class, static fn (CycleA $a): CycleB => new CycleB($a));
}

function workerResources(): ResourceDefinitions
{
    return ResourceDefinitions::create()
        ->factory(
            WorkerResource::class,
            static fn (): WorkerResource => WorkerResource::create(),
            static fn (WorkerResource $resource) => $resource->release(),
            Scope::Worker,
        )
        ->factory(
            WorkerDependent::class,
            static fn (WorkerResource $worker): WorkerDependent => new WorkerDependent($worker),
            static fn (WorkerDependent $resource) => $resource->release(),
            Scope::Worker,
        )
        ->factory(
            PerCaseResource::class,
            static fn (WorkerResource $worker): PerCaseResource => new PerCaseResource($worker),
            static fn (PerCaseResource $resource) => $resource->release(),
        )
        ->factory(
            WorkerNeedsTest::class,
            static fn (PerCaseResource $case): WorkerNeedsTest => new WorkerNeedsTest($case),
            null,
            Scope::Worker,
        )
        ->factory(
            BrokenWorker::class,
            static fn (WorkerResource $worker): BrokenWorker => new BrokenWorker($worker),
            null,
            Scope::Worker,
        )
        ->factory(
            WorkerCleanupFailing::class,
            static fn (): WorkerCleanupFailing => new WorkerCleanupFailing(),
            static fn (WorkerCleanupFailing $resource) => $resource->release(),
            Scope::Worker,
        )
        ->factory(
            BrokenWorkerOnCleanup::class,
            static fn (WorkerCleanupFailing $worker): BrokenWorkerOnCleanup => new BrokenWorkerOnCleanup($worker),
            null,
            Scope::Worker,
        )
        ->factory(
            CleanupFailing::class,
            static fn (): CleanupFailing => new CleanupFailing(),
            static fn (CleanupFailing $resource) => $resource->release(),
        );
}

/** @return array{0: PlanningResult, 1: RunResult} */
function runCode(string $code, ResourceDefinitions $resources): array
{
    $directory = fixture($code);
    $tests = (new Discovery())->discover([$directory], $directory);
    $planning = (new Planner($resources))->planAll($tests);
    $result = (new Runner($resources))->run($planning->plans);

    return [$planning, $result];
}

function planError(string $code, ResourceDefinitions $resources, string $needle, string $filename = 'test.test.php'): void
{
    $directory = fixture($code, $filename);
    $tests = (new Discovery())->discover([$directory], $directory);
    $planning = (new Planner($resources))->planAll($tests);

    checkSame(1, count($planning->errors), 'Expected one planning error.');
    check(
        str_contains($planning->errors[0]['message'], $needle),
        'Planning error should contain "' . $needle . '", got: ' . $planning->errors[0]['message'],
    );
}

/** @return array{exit: int, stdout: string, stderr: string} */
function cli(array $arguments, ?string $cwd = null): array
{
    $root = dirname(__DIR__, 2);
    $workingDirectory = $cwd ?? $root;
    $command = array_merge([PHP_BINARY, $root . '/bin/kaly-tests'], $arguments);
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-engine-cli-err-');

    if ($stderrFile === false) {
        throw new RuntimeException('Cannot create CLI stderr capture file.');
    }

    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['file', $stderrFile, 'w']],
        $pipes,
        $workingDirectory,
    );

    if (!is_resource($process)) {
        if (is_file($stderrFile)) {
            unlink($stderrFile);
        }

        throw new RuntimeException('Cannot start kaly-tests.');
    }

    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';

    if (is_file($stderrFile)) {
        unlink($stderrFile);
    }

    return [
        'exit' => $exit,
        'stdout' => (string) $stdout,
        'stderr' => $stderr,
    ];
}

// ---------------------------------------------------------------------------
// Discovery
// ---------------------------------------------------------------------------

$directory = fixture(<<<'PHP'
return [
    \Kaly\Tests\test('one', function (): void {}),
    \Kaly\Tests\test('two', function (): void {}),
];
PHP);

$discovered = (new Discovery())->discover([$directory], $directory);
checkSame(2, count($discovered), 'Discovery returns two definitions.');
checkSame('test.test.php::one', $discovered[0]->id, 'Discovery builds a stable id.');
checkSame('test.test.php::two', $discovered[1]->id, 'Discovery keeps the second id.');

$single = fixture('return \Kaly\Tests\test("single", function (): void {});');
checkSame(1, count((new Discovery())->discover([$single], $single)), 'A file may return a single definition.');

expectDiscoveryError('return "not a definition";', 'must return a TestDefinition');
expectDiscoveryError('echo "noise"; return [\Kaly\Tests\test("x", function (): void {})];', 'unexpected output');
expectDiscoveryError('echo "noise"; return [\Kaly\Tests\test("x", function (): void {})];', '\'noise\'');
expectDiscoveryError('use Fiber; return [\Kaly\Tests\test("x", function (): void {})];', 'Discovery failed in test.test.php');
expectDiscoveryError('use Fiber; return [\Kaly\Tests\test("x", function (): void {})];', 'PHP Warning:');

$suppressedDirectory = fixture('@trigger_error("expected", E_USER_WARNING); return [\Kaly\Tests\test("x", function (): void {})];');
checkSame(1, count((new Discovery())->discover([$suppressedDirectory], $suppressedDirectory)), 'A deliberately suppressed warning does not reject discovery.');
expectDiscoveryError('return [', 'Could not load');

$duplicateDirectory = fixture(<<<'PHP'
return [
    \Kaly\Tests\test('same', function (): void {}),
    \Kaly\Tests\test('same', function (): void {}),
];
PHP);

try {
    (new Discovery())->discover([$duplicateDirectory], $duplicateDirectory);
    check(false, 'Duplicate ids must be rejected.');
} catch (DiscoveryError $exception) {
    check(str_contains($exception->getMessage(), 'Duplicate test id'), 'Duplicate ids are reported.');
}

$emptyDirectory = sys_get_temp_dir() . '/kaly-tests-empty-' . bin2hex(random_bytes(6));
mkdir($emptyDirectory, 0o777, true);
SmokeState::$fixtures[] = $emptyDirectory;

try {
    (new Discovery())->discover([$emptyDirectory], $emptyDirectory);
    check(false, 'An empty test directory must be rejected.');
} catch (DiscoveryError $exception) {
    check(str_contains($exception->getMessage(), 'No test files'), 'An empty test directory is reported.');
}

expectDiscoveryError('return [];', 'returned no definitions');

// ---------------------------------------------------------------------------
// Planning
// ---------------------------------------------------------------------------

$resourceSet = resources();

// ---------------------------------------------------------------------------
// Class-based object model
// ---------------------------------------------------------------------------

$objectDirectory = fixture(<<<'PHP'
use Kaly\Tests\Dataset;
use Kaly\Tests\Skip;
use Kaly\Tests\Test;
use Kaly\Tests\TestCase;
use Kaly\Tests\Smoke\Tracked;

use function Kaly\Tests\expect;

abstract class ContractObjectFixtureBase extends TestCase
{
    public function testInheritedContract(): void
    {
        expect($this->contractValue())->toBe(7);
    }

    protected function contractValue(): int
    {
        return 7;
    }
}

final class ContractObjectFixture extends ContractObjectFixtureBase
{
    public static int $instances = 0;

    public function __construct()
    {
        self::$instances++;
    }

    public function testConvention(Tracked $tracked): void
    {
        expect($tracked)->toBeInstanceOf(Tracked::class);
    }

    #[Test('named object scenario')]
    #[Dataset(['low' => [1], 'high' => [2]])]
    public function datasetMethod(int $value): void
    {
        expect($value)->toBeGreaterThan(0);
    }

    #[Test]
    #[Skip('object skip')]
    public function skippedMethod(): void
    {
        expect(true)->toBeTrue();
    }
}
PHP, 'ContractObjectTest.php');
file_put_contents($objectDirectory . '/SkippedObjectTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\Skip;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

#[Skip('object class skip')]
final class SkippedObjectTest extends TestCase
{
    public function testSkippedByClass(): void
    {
        expect(true)->toBeTrue();
    }
}
PHP);

$objectTests = (new Discovery())->discover([$objectDirectory], $objectDirectory);
$objectPlanning = (new Planner($resourceSet))->planAll($objectTests);
$objectResult = (new Runner($resourceSet))->run($objectPlanning->plans);

checkSame(0, count($objectPlanning->errors), 'Class-based tests plan without error.');
checkSame(6, count($objectResult->results), 'Class-based discovery includes conventional, named, dataset, inherited and skipped cases.');

$objectById = [];
foreach ($objectResult->results as $case) {
    $objectById[$case->id] = $case;
}

checkSame(TestStatus::Passed, $objectById['ContractObjectFixture::testConvention']->status, 'A conventional object method passes with resource injection.');
checkSame(TestStatus::Passed, $objectById['ContractObjectFixture::testInheritedContract']->status, 'An inherited object method passes.');
checkSame(TestStatus::Passed, $objectById['ContractObjectFixture::datasetMethod::low']->status, 'A named object dataset case passes.');
checkSame(TestStatus::Passed, $objectById['ContractObjectFixture::datasetMethod::high']->status, 'The second object dataset case passes.');
checkSame(TestStatus::Skipped, $objectById['ContractObjectFixture::skippedMethod']->status, 'A #[Skip] object method is skipped.');
checkSame('object skip', $objectById['ContractObjectFixture::skippedMethod']->message, 'A #[Skip] object method keeps its reason.');
checkSame(TestStatus::Skipped, $objectById['SkippedObjectTest::testSkippedByClass']->status, 'A #[Skip] object class skips its methods.');
checkSame('object class skip', $objectById['SkippedObjectTest::testSkippedByClass']->message, 'A #[Skip] object class keeps its reason.');
checkSame(4, \ContractObjectFixture::$instances, 'A fresh object instance is created for every executed case, including dataset rows, and none for a static skip.');

$coexistDirectory = fixture(<<<'PHP'
return [
    \Kaly\Tests\test('functional coexistence', function (): void {
        \Kaly\Tests\expect(1)->toBe(1);
    }),
];
PHP, 'functional.test.php');
file_put_contents($coexistDirectory . '/CoexistingObjectTest.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class CoexistingObjectTest extends TestCase
{
    public function testObjectCoexistence(): void
    {
        expect(2)->toBe(2);
    }
}
PHP);

$coexistingTests = (new Discovery())->discover([$coexistDirectory], $coexistDirectory);
checkSame(2, count($coexistingTests), 'Functional and object test files coexist in one inventory.');
checkSame('CoexistingObjectTest::testObjectCoexistence', $coexistingTests[0]->id, 'Object discovery uses the canonical symbolic identity: fully qualified class and method, without a file component.');
checkSame('functional.test.php::functional coexistence', $coexistingTests[1]->id, 'Functional discovery keeps its existing identity.');

expectDiscoveryError(<<<'PHP'
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class StaticObjectFixture extends TestCase
{
    public static function testStatic(): void
    {
        expect(true)->toBeTrue();
    }
}
PHP, 'must be an instance method', 'StaticObjectTest.php');

expectDiscoveryError(<<<'PHP'
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class PrivateObjectFixture extends TestCase
{
    private function testPrivate(): void
    {
        expect(true)->toBeTrue();
    }
}
PHP, 'must be public', 'PrivateObjectTest.php');

expectDiscoveryError(<<<'PHP'
use Kaly\Tests\TestCase;

final class EmptyObjectFixture extends TestCase
{
}
PHP, 'does not declare any test method', 'EmptyObjectTest.php');

expectDiscoveryError(<<<'PHP'
final class NotATestCaseFixture
{
}
PHP, 'does not declare a concrete test class', 'NotATestCaseTest.php');

$plainObjectDirectory = fixture(<<<'PHP'
use Kaly\Tests\Dataset;
use Kaly\Tests\Test;

use function Kaly\Tests\expect;

abstract class PlainSharedContract
{
    #[Test]
    public function inheritedBehavior(): void
    {
        expect(true)->toBeTrue();
    }
}

final class PlainObjectFixture extends PlainSharedContract
{
    #[Test]
    public function attributedMethod(): void
    {
        expect(1)->toBe(1);
    }

    #[Test('plain named scenario')]
    #[Dataset(['low' => [1], 'high' => [2]])]
    public function namedWithDataset(int $value): void
    {
        expect($value)->toBeGreaterThan(0);
    }

    public function testNotDiscoveredWithoutInheritance(): void
    {
        expect(true)->toBeTrue();
    }
}

final class PlainHelperOnly
{
    public function assist(): int
    {
        return 1;
    }
}
PHP, 'PlainObjectTest.php');

$plainObjectTests = (new Discovery())->discover([$plainObjectDirectory], $plainObjectDirectory);
$plainObjectIds = array_map(static fn($test): string => $test->id, $plainObjectTests);
checkSame(
    [
        'PlainObjectFixture::inheritedBehavior',
        'PlainObjectFixture::attributedMethod',
        'PlainObjectFixture::namedWithDataset',
    ],
    $plainObjectIds,
    'An ordinary class is discovered through #[Test] alone, including inherited attributed methods.',
);

$plainObjectPlanning = (new Planner($resourceSet))->planAll($plainObjectTests);
$plainObjectResult = (new Runner($resourceSet))->run($plainObjectPlanning->plans);
checkSame(0, count($plainObjectPlanning->errors), 'Plain object tests plan without error.');
checkSame(4, count($plainObjectResult->results), 'Plain object execution covers inherited, attributed and dataset cases without the test* convention.');

planError(<<<'PHP'
use Kaly\Tests\Test;
use Kaly\Tests\Smoke\Tracked;

final class PlainConstructorFixture
{
    public function __construct(Tracked $tracked)
    {
    }

    #[Test]
    public function neverRuns(): void
    {
    }
}
PHP, $resourceSet, 'Constructor injection is not supported', 'PlainConstructorTest.php');

planError(<<<'PHP'
use Kaly\Tests\TestCase;
use Kaly\Tests\Smoke\Tracked;

use function Kaly\Tests\expect;

final class ConstructorObjectFixture extends TestCase
{
    public function __construct(Tracked $tracked)
    {
    }

    public function testConstructorInjection(): void
    {
        expect(true)->toBeTrue();
    }
}
PHP, $resourceSet, 'Constructor injection is not supported', 'ConstructorObjectTest.php');

// Resource catalogue: single authoritative factory-signature interpretation.
$duplicateDefinitions = ResourceDefinitions::create()
    ->factory(Tracked::class, static fn (): Tracked => Tracked::create());
try {
    $duplicateDefinitions->factory(Tracked::class, static fn (): Tracked => Tracked::create());
    check(false, 'Duplicate resource registration is refused.');
} catch (\Kaly\Tests\Resource\ResourceException $exception) {
    check(str_contains($exception->getMessage(), 'already defined'), 'A registered factory cannot be replaced, so cached dependencies cannot go stale.');
}

$orderedDefinitions = ResourceDefinitions::create()
    ->factory(Tracked::class, static fn (): Tracked => Tracked::create())
    ->factory(Dependent::class, static fn (Tracked $tracked): Dependent => new Dependent($tracked));
$firstResolution = $orderedDefinitions->factoryDependencies(Dependent::class);
$secondResolution = $orderedDefinitions->factoryDependencies(Dependent::class);
checkSame([Tracked::class], $firstResolution, 'Factory dependencies are the ordered validated parameter types.');
checkSame($firstResolution, $secondResolution, 'Factory dependency resolution is deterministic and cached.');

$constructorLifecycleDirectory = fixture(<<<'PHP'
use Kaly\Tests\TestCase;
use Kaly\Tests\Smoke\Tracked;

use function Kaly\Tests\expect;
use function Kaly\Tests\skip;

final class ConstructorAssertionFixture extends TestCase
{
    public function __construct()
    {
        expect(true)->toBeTrue();
    }

    public function testWithoutAssertion(): void
    {
    }
}

final class ConstructorFailureFixture extends TestCase
{
    public function __construct()
    {
        expect(1)->toBe(2);
    }

    public function testNeverRuns(Tracked $tracked): void
    {
        expect(true)->toBeTrue();
    }
}

final class ConstructorSkipFixture extends TestCase
{
    public function __construct()
    {
        skip('constructor');
    }

    public function testNeverRuns(): void
    {
        expect(true)->toBeTrue();
    }
}
PHP, 'ConstructorLifecycleTest.php');
$trackedReleasedBeforeConstruction = \Kaly\Tests\Smoke\Tracked::$released;
$constructorLifecycleTests = (new Discovery())->discover([$constructorLifecycleDirectory], $constructorLifecycleDirectory);
$constructorLifecyclePlanning = (new Planner($resourceSet))->planAll($constructorLifecycleTests);
$constructorLifecycleResult = (new Runner($resourceSet))->run($constructorLifecyclePlanning->plans);
$constructorLifecycleById = [];

foreach ($constructorLifecycleResult->results as $case) {
    $constructorLifecycleById[$case->id] = $case;
}

$constructorAssertionCase = $constructorLifecycleById['ConstructorAssertionFixture::testWithoutAssertion'];
checkSame(TestStatus::Risky, $constructorAssertionCase->status, 'A constructor assertion does not satisfy the test-body assertion requirement.');
checkSame('No assertion was executed.', $constructorAssertionCase->message, 'The assertion-free object method remains risky after construction.');
$constructorFailureCase = $constructorLifecycleById['ConstructorFailureFixture::testNeverRuns'];
checkSame(TestStatus::Failed, $constructorFailureCase->status, 'A constructor assertion failure fails before the method body.');
checkSame(null, $constructorFailureCase->failureKind, 'A constructor assertion is neither a method-body nor resource assertion.');
checkSame($trackedReleasedBeforeConstruction + 1, \Kaly\Tests\Smoke\Tracked::$released, 'Resources acquired before a constructor failure are still cleaned up.');
$constructorSkipCase = $constructorLifecycleById['ConstructorSkipFixture::testNeverRuns'];
checkSame(TestStatus::Error, $constructorSkipCase->status, 'A constructor cannot dynamically skip a test case.');
check(str_contains($constructorSkipCase->message, 'skip() is not allowed outside the test body'), 'The constructor skip diagnostic is explicit.');

$functionScopedDirectory = fixture(<<<'PHP'
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

function makeFunctionScopedFixture(): object
{
    $replacement = 'value';
    $value = "{$replacement}";

    class FunctionScopedLocalFixture extends TestCase
    {
        public function testLocalDeclarationIsNotATest(): void
        {
            expect(true)->toBeTrue();
        }
    }

    return new FunctionScopedLocalFixture();
}

makeFunctionScopedFixture();

final class FunctionScopedObjectFixture extends TestCase
{
    public function testFunctionScopedHelperIsIgnored(): void
    {
        expect(true)->toBeTrue();
    }
}
PHP, 'FunctionScopedObjectTest.php');
$functionScopedTests = (new Discovery())->discover([$functionScopedDirectory], $functionScopedDirectory);
checkSame(1, count($functionScopedTests), 'A function-scoped helper class is excluded from object discovery.');
checkSame('FunctionScopedObjectFixture::testFunctionScopedHelperIsIgnored', $functionScopedTests[0]->id, 'The concrete object test is still discovered beside a function-scoped helper.');

$conditionalClassDirectory = fixture(<<<'PHP'
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

if (PHP_VERSION_ID >= 80300) {
    final class ConditionalObjectFixture extends TestCase
    {
        public function testConditionalClassIsDiscoveredOnce(): void
        {
            expect(true)->toBeTrue();
        }
    }
} else {
    final class ConditionalObjectFixture extends TestCase
    {
        public function testConditionalClassIsDiscoveredOnce(): void
        {
            expect(true)->toBeTrue();
        }
    }
}
PHP, 'ConditionalObjectTest.php');
$conditionalClassTests = (new Discovery())->discover([$conditionalClassDirectory], $conditionalClassDirectory);
checkSame(1, count($conditionalClassTests), 'Alternative conditional declarations of one class are deduplicated.');
checkSame('ConditionalObjectFixture::testConditionalClassIsDiscoveredOnce', $conditionalClassTests[0]->id, 'The runtime conditional object test is discovered.');

$objectCliDirectory = fixture(<<<'PHP'
use Kaly\Tests\Dataset;
use Kaly\Tests\Test;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class AliasObjectFixture extends TestCase
{
    #[Test('custom object scenario')]
    #[Dataset(['low' => [1], 'high' => [2]])]
    public function named(int $value): void
    {
        expect($value)->toBeGreaterThan(0);
    }

    public function testLineTarget(): void
    {
        expect(3)->toBe(3);
    }
}
PHP, 'AliasObjectTest.php');

$objectAliasRun = cli([
    '--tests=' . $objectCliDirectory,
    '--id=AliasObjectFixture::named::low',
]);
checkSame(0, $objectAliasRun['exit'], 'A canonical symbolic identity selects one exact dataset case.');
check(str_contains($objectAliasRun['stdout'], 'PASSED  named::low'), 'The exact identity selects the matching dataset case.');
check(!str_contains($objectAliasRun['stdout'], 'PASSED  named::high'), 'The exact identity does not widen to other dataset cases.');

$objectAliasBaseRun = cli([
    '--tests=' . $objectCliDirectory,
    '--id=AliasObjectFixture::named',
]);
checkSame(0, $objectAliasBaseRun['exit'], 'A canonical symbolic identity without a case suffix selects its dataset.');
check(str_contains($objectAliasBaseRun['stdout'], 'PASSED  named::low'), 'The exact base identity keeps the first dataset case.');
check(str_contains($objectAliasBaseRun['stdout'], 'PASSED  named::high'), 'The exact base identity keeps every dataset case.');

$objectLegacyRun = cli([
    '--tests=' . $objectCliDirectory,
    '--id=' . $objectCliDirectory . '/AliasObjectTest.php::AliasObjectFixture::named::low',
]);
checkSame(2, $objectLegacyRun['exit'], 'A file-prefixed class identity is not an identity anymore.');
check(str_contains($objectLegacyRun['stderr'], 'Unknown exact test or case identity'), 'The rejected file-prefixed identity is explicit.');

$objectFilterRun = cli([
    '--tests=' . $objectCliDirectory,
    '--filter=custom object scenario',
]);
checkSame(0, $objectFilterRun['exit'], 'A custom display name still selects its test through --filter.');
check(str_contains($objectFilterRun['stdout'], 'PASSED  named::low'), 'The filter on a display name resolves to the symbolic case identity.');

$lineTarget = null;
foreach (file($objectCliDirectory . '/AliasObjectTest.php') ?: [] as $lineNumber => $lineContents) {
    if (str_contains($lineContents, 'function testLineTarget')) {
        $lineTarget = $lineNumber + 1;
        break;
    }
}
check(is_int($lineTarget), 'The object method line can be located for targeted selection.');
$objectLineRun = cli([
    '--tests=' . $objectCliDirectory,
    $objectCliDirectory . '/AliasObjectTest.php:' . $lineTarget,
]);
checkSame(0, $objectLineRun['exit'], 'A FILE:LINE target selects an object method.');
check(str_contains($objectLineRun['stdout'], 'PASSED  LineTarget'), 'The object FILE:LINE target executes the containing method.');
check(!str_contains($objectLineRun['stdout'], 'PASSED  named::'), 'The object FILE:LINE target does not widen to other methods.');

$objectFileRun = cli([
    '--tests=' . $objectCliDirectory,
    $objectCliDirectory . '/AliasObjectTest.php',
]);
checkSame(0, $objectFileRun['exit'], 'A positional FILE target selects an object test file.');
check(str_contains($objectFileRun['stdout'], 'PASSED  named::low'), 'The object FILE target includes dataset cases.');
check(str_contains($objectFileRun['stdout'], 'PASSED  LineTarget'), 'The object FILE target includes conventional methods.');

$objectCollisionDirectory = fixture(<<<'PHP'
use Kaly\Tests\Dataset;
use Kaly\Tests\Test;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class AliasCollisionFixture extends TestCase
{
    #[Test('foo::bar')]
    public function first(): void
    {
        expect(true)->toBeTrue();
    }

    #[Test('foo')]
    #[Dataset(['bar' => []])]
    public function second(): void
    {
        expect(true)->toBeTrue();
    }
}
PHP, 'AliasCollisionTest.php');
$objectCollisionRun = cli([
    '--tests=' . $objectCollisionDirectory,
    '--id=AliasCollisionFixture::second::bar',
]);
checkSame(0, $objectCollisionRun['exit'], 'Display names colliding across methods cannot collide identities: methods carry the identity.');
check(str_contains($objectCollisionRun['stdout'], 'PASSED  second::bar'), 'The colliding display names keep distinct symbolic identities.');
checkSame(1, substr_count($objectCollisionRun['stdout'], 'PASSED'), 'The exact identity executes only the targeted case.');

$crossFileDirectory = fixture(<<<'PHP'
    use Kaly\Tests\TestCase;

    require_once __DIR__ . '/Support/CrossFileContractTestCase.php';

    final class CrossFileMemoryCacheTest extends CrossFileContractTestCase
    {
        protected function expectedValue(): int
        {
            return 11;
        }
    }
    PHP, 'MemoryCacheTest.php');
mkdir($crossFileDirectory . '/Support');
file_put_contents($crossFileDirectory . '/Support/CrossFileContractTestCase.php', <<<'PHP'
    <?php
    declare(strict_types=1);

    use Kaly\Tests\TestCase;

    use function Kaly\Tests\expect;

    abstract class CrossFileContractTestCase extends TestCase
    {
        abstract protected function expectedValue(): int;

        public function testInheritedContract(): void
        {
            expect($this->expectedValue())->toBe(11);
        }
    }
    PHP);
file_put_contents($crossFileDirectory . '/RedisCacheTest.php', <<<'PHP'
    <?php
    declare(strict_types=1);

    use Kaly\Tests\TestCase;

    require_once __DIR__ . '/Support/CrossFileContractTestCase.php';

    final class CrossFileRedisCacheTest extends CrossFileContractTestCase
    {
        protected function expectedValue(): int
        {
            return 11;
        }
    }
    PHP);

$crossFileTests = (new Discovery())->discover([$crossFileDirectory], $crossFileDirectory);
checkSame(2, count($crossFileTests), 'Discovery loads concrete tests using one cross-file support contract.');
checkSame(
    [
        'CrossFileMemoryCacheTest::testInheritedContract',
        'CrossFileRedisCacheTest::testInheritedContract',
    ],
    array_map(static fn($test): string => $test->id, $crossFileTests),
    'Cross-file inherited methods carry the identity of their concrete executing class.',
);

$isolatedObjectRun = cli([
    '--tests=' . $crossFileDirectory,
    $crossFileDirectory . '/MemoryCacheTest.php',
]);
checkSame(0, $isolatedObjectRun['exit'], 'An isolated object test explicitly loads its cross-file parent.');
check(
    str_contains($isolatedObjectRun['stdout'], 'PASSED  InheritedContract'),
    'The isolated child executes the inherited contract.',
);
check(
    substr_count($isolatedObjectRun['stdout'], 'PASSED  InheritedContract') === 1,
    'The isolated child does not load the sibling implementation.',
);

$crossFileJsonPath = $crossFileDirectory . '/parallel.json';
$parallelObjectRun = cli([
    '--tests=' . $crossFileDirectory,
    '--workers=2',
    '--json=' . $crossFileJsonPath,
]);
checkSame(0, $parallelObjectRun['exit'], 'Workers reconstruct object tests with a cross-file parent.');
$crossFileJson = json_decode((string) file_get_contents($crossFileJsonPath), true);
checkSame(2, $crossFileJson['workerCount'] ?? null, 'The cross-file object run uses two workers.');
checkSame(2, $crossFileJson['totals']['passed'] ?? null, 'Both cross-file object implementations pass in parallel.');

$memoryCase = null;

foreach ($crossFileJson['tests'] ?? [] as $case) {
    if (($case['id'] ?? '') === 'CrossFileMemoryCacheTest::testInheritedContract') {
        $memoryCase = $case;
    }
}

check(is_array($memoryCase), 'The parallel object JSON contains the memory implementation case.');
checkSame('method', $memoryCase['declarationKind'] ?? null, 'Object JSON exposes a method declaration kind.');
checkSame('CrossFileMemoryCacheTest', $memoryCase['class'] ?? null, 'Object JSON exposes the concrete test class.');
checkSame('testInheritedContract', $memoryCase['method'] ?? null, 'Object JSON exposes the test method.');
checkSame(
    'CrossFileMemoryCacheTest::testInheritedContract',
    $memoryCase['name'] ?? null,
    'Object JSON exposes the declaration name.',
);

$preloadDirectory = fixture(<<<'PHP'
    use Kaly\Tests\TestCase;

    use function Kaly\Tests\expect;

    final class AlreadyAutoloadedObjectTest extends TestCase
    {
        public function testAlreadyLoaded(): void
        {
            expect(true)->toBeTrue();
        }
    }
    PHP, 'PreloadedObjectTest.php');
file_put_contents(
    $preloadDirectory . '/bootstrap.php',
    "<?php\ndeclare(strict_types=1);\n\nrequire_once __DIR__ . '/PreloadedObjectTest.php';\n",
);
$preloadedObjectRun = cli([
    '--tests=' . $preloadDirectory,
    '--bootstrap=' . $preloadDirectory . '/bootstrap.php',
]);
checkSame(
    0,
    $preloadedObjectRun['exit'],
    'Discovery accepts an object test file already loaded by the project autoloader or bootstrap.',
);

$autoloadedContractDirectory = fixture(<<<'PHP'
    final class AutoloadedMemoryCacheTest extends AutoloadedContractTestCase
    {
        protected function expectedValue(): int
        {
            return 12;
        }
    }
    PHP, 'AutoloadMemoryCacheTest.php');
mkdir($autoloadedContractDirectory . '/Support');
file_put_contents($autoloadedContractDirectory . '/Support/AutoloadedContractTestCase.php', <<<'PHP'
    <?php
    declare(strict_types=1);

    use Kaly\Tests\TestCase;

    use function Kaly\Tests\expect;

    abstract class AutoloadedContractTestCase extends TestCase
    {
        abstract protected function expectedValue(): int;

        public function testAutoloadedContract(): void
        {
            expect($this->expectedValue())->toBe(12);
        }
    }
    PHP);
file_put_contents($autoloadedContractDirectory . '/autoload.php', <<<'PHP'
    <?php
    declare(strict_types=1);

    spl_autoload_register(static function (string $class): void {
        if ($class === 'AutoloadedContractTestCase') {
            require_once __DIR__ . '/Support/AutoloadedContractTestCase.php';
        }
    });

    // Simulate a parent already loaded through the project autoloader before
    // discovery starts.
    class_exists('AutoloadedContractTestCase');
    PHP);
$autoloadedContractRun = cli([
    '--tests=' . $autoloadedContractDirectory,
    '--bootstrap=' . $autoloadedContractDirectory . '/autoload.php',
    $autoloadedContractDirectory . '/AutoloadMemoryCacheTest.php',
]);
checkSame(
    0,
    $autoloadedContractRun['exit'],
    'An isolated object test resolves a parent already loaded through the project autoloader.',
);
check(
    str_contains($autoloadedContractRun['stdout'], 'PASSED  AutoloadedContract'),
    'The autoloaded parent contract executes through its concrete child.',
);

expectDiscoveryError(<<<'PHP'
    use Kaly\Tests\TestCase;

    abstract class AbstractOnlyObjectTest extends TestCase
    {
        public function testContract(): void
        {
        }
    }
    PHP, 'declares only abstract test classes', 'AbstractOnlyTest.php');

$sharedParentDirectory = fixture(<<<'PHP'
    use Kaly\Tests\TestCase;

    require_once __DIR__ . '/SharedContractTest.php';

    final class SharedParentImplementationTest extends SharedContractTest
    {
    }
    PHP, 'ImplementationTest.php');
file_put_contents($sharedParentDirectory . '/SharedContractTest.php', <<<'PHP'
    <?php
    declare(strict_types=1);

    use Kaly\Tests\TestCase;

    abstract class SharedContractTest extends TestCase
    {
        public function testSharedContract(): void
        {
        }
    }
    PHP);

try {
    (new Discovery())->discover([$sharedParentDirectory], $sharedParentDirectory);
    check(false, 'A shared parent declared in another test file must be rejected.');
} catch (DiscoveryError $exception) {
    check(
        str_contains($exception->getMessage(), 'another *Test.php file'),
        'A cross-test-file parent is rejected with an explicit discovery error.',
    );
}

planError(
    'return [\Kaly\Tests\test("unregistered", function (\Kaly\Tests\Smoke\Unknown $unknown): void {})];',
    $resourceSet,
    'not a registered resource',
);

planError(
    'return [\Kaly\Tests\test("nullable", function (?\Kaly\Tests\Smoke\Tracked $tracked): void {})];',
    $resourceSet,
    'nullable',
);

// Use a non-null default: `Tracked $tracked = null` relies on the implicit
// nullable form that PHP 8.4 deprecated, and discovery must not see that
// deprecation as test output.
planError(
    'return [\Kaly\Tests\test("default", function (\Kaly\Tests\Smoke\Defaulted $value = new \Kaly\Tests\Smoke\Defaulted()): void {})];',
    $resourceSet,
    'default value',
);

planError(
    'return [\Kaly\Tests\test("union", function (\Kaly\Tests\Smoke\Tracked|\Kaly\Tests\Smoke\Dependent $value): void {})];',
    $resourceSet,
    'ambiguous',
);

planError(
    'return [\Kaly\Tests\test("container", function (\Psr\Container\ContainerInterface $container): void {})];',
    $resourceSet,
    'container itself',
);

planError(
    'return [\Kaly\Tests\test("cycle", function (\Kaly\Tests\Smoke\CycleA $a): void {})];',
    $resourceSet,
    'Circular resource dependency',
);

planError(
    'return [\Kaly\Tests\test("collision", function (\Kaly\Tests\Smoke\Tracked $tracked): void {})->with([\Kaly\Tests\Smoke\Tracked::create()])];',
    $resourceSet,
    'registered resource',
);

planError(
    'return [\Kaly\Tests\test("type", function (int $value): void {})->with(["value" => "nope"])];',
    $resourceSet,
    'does not match int',
);

planError(
    'return [\Kaly\Tests\test("partial", function (int $value): void {})->with([1])->with([])];',
    $resourceSet,
    'provided by 1 of 2',
);

$namedDirectory = fixture(<<<'PHP'
return [
    \Kaly\Tests\test('named', function (int $rate): void {
        \Kaly\Tests\expect($rate)->toBe(1);
    })
        ->withNamed('low', ['rate' => 1])
        ->withNamed('high', ['rate' => 2]),
];
PHP);
$namedTests = (new Discovery())->discover([$namedDirectory], $namedDirectory);
$namedPlanning = (new Planner($resourceSet))->planAll($namedTests);
checkSame(0, count($namedPlanning->errors), 'Named datasets plan without error.');
checkSame('test.test.php::named::low', $namedPlanning->plans[0]->cases[0]->id, 'Named dataset keeps a stable case id.');
checkSame('test.test.php::named::high', $namedPlanning->plans[0]->cases[1]->id, 'Named dataset keeps the second case id.');

$iterableDirectory = fixture(<<<'PHP'
function rates(): iterable
{
    yield 'low' => [1, 1];
    yield [2, 2];
}

return [
    \Kaly\Tests\test('iterable dataset', function (int $rate, int $expected): void {
        \Kaly\Tests\expect($rate)->toBe($expected);
    })->withDataset(rates()),
];
PHP);
$iterableTests = (new Discovery())->discover([$iterableDirectory], $iterableDirectory);
$iterablePlanning = (new Planner($resourceSet))->planAll($iterableTests);
checkSame(0, count($iterablePlanning->errors), 'An iterable dataset plans without error.');
checkSame('test.test.php::iterable dataset::low', $iterablePlanning->plans[0]->cases[0]->id, 'A string key names an iterable case.');
checkSame('test.test.php::iterable dataset::#2', $iterablePlanning->plans[0]->cases[1]->id, 'An anonymous iterable case is numbered by its position.');

$duplicateDirectory = fixture(<<<'PHP'
return [
    \Kaly\Tests\test('price', function (int $value): void {
        \Kaly\Tests\expect($value)->toBe(2);
    })->withNamed('vat', ['value' => 1]),
    \Kaly\Tests\test('price::vat', function (): void {
        \Kaly\Tests\expect(1)->toBe(1);
    }),
];
PHP);
$duplicateTests = (new Discovery())->discover([$duplicateDirectory], $duplicateDirectory);
$duplicatePlanning = (new Planner($resourceSet))->planAll($duplicateTests);
checkSame(1, count($duplicatePlanning->plans), 'Only the first definition with a duplicate case id is planned.');
checkSame(1, count($duplicatePlanning->errors), 'A duplicate final case id is a planning error.');
check(
    str_contains($duplicatePlanning->errors[0]['message'], 'declared more than once'),
    'The duplicate id error is explicit.',
);

// ---------------------------------------------------------------------------
// Execution
// ---------------------------------------------------------------------------

$executionCode = <<<'PHP'
return [
    \Kaly\Tests\test('pass', function (): void {
        \Kaly\Tests\expect(1)->toBe(1);
    }),
    \Kaly\Tests\test('fail', function (): void {
        \Kaly\Tests\expect(1)->toBe(2);
    }),
    \Kaly\Tests\test('error', function (): void {
        throw new RuntimeException('boom');
    }),
    \Kaly\Tests\test('expected', function (): void {
        \Kaly\Tests\expect(function (): void {
            throw new RuntimeException('expected');
        })->toThrow(RuntimeException::class);
    }),
    \Kaly\Tests\test('skipped', function (): void {})->skip('later'),
    \Kaly\Tests\test('risky', function (): void {}),
];
PHP;

[, $result] = runCode($executionCode, ResourceDefinitions::create());
checkSame(6, count($result->results), 'Six execution cases are reported.');

$byId = [];
foreach ($result->results as $case) {
    $byId[$case->id] = $case;
}

checkSame(TestStatus::Passed, $byId['test.test.php::pass']->status, 'A passing test is passed.');
checkSame(TestStatus::Failed, $byId['test.test.php::fail']->status, 'A failed assertion is failed.');
check(str_contains($byId['test.test.php::fail']->message, 'Expected 2'), 'The failure message is localised.');
checkSame(TestStatus::Error, $byId['test.test.php::error']->status, 'An unexpected exception is an error.');
checkSame(TestStatus::Passed, $byId['test.test.php::expected']->status, 'An expected exception is a pass.');
checkSame(TestStatus::Skipped, $byId['test.test.php::skipped']->status, 'A skipped test has a distinct status.');
checkSame('later', $byId['test.test.php::skipped']->message, 'A skipped test keeps its reason.');
checkSame(TestStatus::Risky, $byId['test.test.php::risky']->status, 'A test without assertions is risky.');
checkSame(1, $byId['test.test.php::pass']->assertions, 'Passing assertions are counted.');
check(!$result->isSuccessful(), 'A suite with failures is not successful.');

[, $riskyResult] = runCode(
    'return [\Kaly\Tests\test("risky", function (): void {})];',
    ResourceDefinitions::create(),
);
checkSame(TestStatus::Risky, $riskyResult->results[0]->status, 'A lone risky test is risky.');
check(!$riskyResult->isSuccessful(), 'Risky is a failure.');

// ---------------------------------------------------------------------------
// Assertion surface
// ---------------------------------------------------------------------------

$surfaceCode = <<<'PHP'
return [
    \Kaly\Tests\test('extended surface', function (): void {
        \Kaly\Tests\expect('abcd')->notToContain('z');
        \Kaly\Tests\expect(['a' => 1])->notToHaveKey('b');
        \Kaly\Tests\expect(2)->notToBe(1);
        \Kaly\Tests\expect(2)->notToEqual('3');
        \Kaly\Tests\expect('x')->notToBeNull();
        \Kaly\Tests\expect(2)->toBeGreaterThan(1);
        \Kaly\Tests\expect(2)->toBeGreaterThanOrEqual(2);
        \Kaly\Tests\expect(2)->toBeLessThan(3);
        \Kaly\Tests\expect(2)->toBeLessThanOrEqual(2);
        \Kaly\Tests\expect('x')->toBeString();
        \Kaly\Tests\expect(1)->toBeInt();
        \Kaly\Tests\expect(1.5)->toBeFloat();
        \Kaly\Tests\expect([])->toBeArray();
        \Kaly\Tests\expect(true)->toBeBool();
        \Kaly\Tests\expect([])->toBeEmpty();
        \Kaly\Tests\expect([1])->notToBeEmpty();
        \Kaly\Tests\expect('abcd')->toStartWith('ab');
        \Kaly\Tests\expect('abcd')->toEndWith('cd');
        \Kaly\Tests\expect(__FILE__)->toBeFile();
        \Kaly\Tests\expect(__DIR__)->toBeDirectory();
    }),
    \Kaly\Tests\test('negation on an unsupported type', function (): void {
        \Kaly\Tests\expect(123)->notToContain('x');
    }),
    \Kaly\Tests\test('file check on a non-string', function (): void {
        \Kaly\Tests\expect(123)->toBeFile();
    }),
    \Kaly\Tests\test('context', function (): void {
        \Kaly\Tests\expect(['a'], 'the imported worksheet')->toHaveCount(2);
    }),
    \Kaly\Tests\test('location', function (): void {
        \Kaly\Tests\expect(1)->toBe(2);
    }),
    \Kaly\Tests\test('message match', function (): void {
        \Kaly\Tests\expect(static function (): void {
            throw new RuntimeException('Cannot write a non-finite numeric value');
        })->toThrow(RuntimeException::class, messageContains: 'non-finite');
    }),
    \Kaly\Tests\test('message mismatch', function (): void {
        \Kaly\Tests\expect(static function (): void {
            throw new RuntimeException('something else');
        })->toThrow(RuntimeException::class, messageContains: 'non-finite');
    }),
    \Kaly\Tests\test('skip inside toThrow', function (): void {
        \Kaly\Tests\expect(static function (): void {
            \Kaly\Tests\skip('not supported');
        })->toThrow(Throwable::class);
    }),
    \Kaly\Tests\test('assertion inside toThrow', function (): void {
        \Kaly\Tests\expect(static function (): void {
            \Kaly\Tests\expect(1)->toBe(2);
        })->toThrow(Throwable::class);
    }),
];
PHP;

[, $surfaceResult] = runCode($surfaceCode, ResourceDefinitions::create());
$surface = [];
foreach ($surfaceResult->results as $case) {
    $surface[$case->id] = $case;
}

checkSame(TestStatus::Passed, $surface['test.test.php::extended surface']->status, 'Every extended assertion passes.');
checkSame(20, $surface['test.test.php::extended surface']->assertions, 'Every extended assertion is counted.');
checkSame(TestStatus::Failed, $surface['test.test.php::negation on an unsupported type']->status, 'A negated assertion on an unsupported type fails.');
checkContains(
    'toContain() expects a string or an array',
    $surface['test.test.php::negation on an unsupported type']->message,
    'The negation keeps the positive type contract.',
);
checkSame(TestStatus::Failed, $surface['test.test.php::file check on a non-string']->status, 'A file check on a non-string fails.');
checkSame(TestStatus::Failed, $surface['test.test.php::context']->status, 'A failing assertion with a context fails.');
checkContains(
    'the imported worksheet: ',
    $surface['test.test.php::context']->message,
    'The context prefixes the message.',
);
check(($surface['test.test.php::location']->location ?? '') !== '', 'A failure carries a location.');
check(
    preg_match('#test\.test\.php:\d+$#', (string) $surface['test.test.php::location']->location) === 1,
    'The location is file and line.',
);
checkSame(TestStatus::Passed, $surface['test.test.php::message match']->status, 'toThrow matches the message.');
checkSame(TestStatus::Failed, $surface['test.test.php::message mismatch']->status, 'toThrow rejects a different message.');
checkContains(
    'message to contain',
    $surface['test.test.php::message mismatch']->message,
    'The message mismatch is explicit.',
);
checkSame(TestStatus::Skipped, $surface['test.test.php::skip inside toThrow']->status, 'A skip traverses toThrow.');
checkSame(TestStatus::Failed, $surface['test.test.php::assertion inside toThrow']->status, 'An assertion failure traverses toThrow.');
checkContains('Expected 2', $surface['test.test.php::assertion inside toThrow']->message, 'The inner assertion keeps its message.');

$surfaceText = (new TextReporter())->report($surfaceResult);
checkContains('        at ', $surfaceText, 'The text report prints the location.');
checkContains("\u{2713} PASSED  test.test.php::extended surface", $surfaceText, 'Passing cases use a compact visual status prefix.');
checkContains("\u{2717} FAILED  test.test.php::context", $surfaceText, 'Failing cases use a compact visual status prefix.');

$coloredSurfaceText = (new TextReporter(color: true))->report($surfaceResult);
checkContains("\033[32m\u{2713} PASSED ", $coloredSurfaceText, 'TTY-enabled output colors passing statuses green.');
checkContains("\033[31m\u{2717} FAILED ", $coloredSurfaceText, 'TTY-enabled output colors failing statuses red.');

$groupedOutputResult = new RunResult(
    [
        new TestResult('GroupedOutputTest::testFirst', TestStatus::Passed),
        new TestResult('functional.test.php::between', TestStatus::Passed),
        new TestResult('GroupedOutputTest::testSecond::low', TestStatus::Passed),
    ],
    planningErrors: [],
    durationMs: 0.0,
);
$groupedOutputText = (new TextReporter())->report($groupedOutputResult);
checkContains(
    "GroupedOutputTest\n\u{2713} PASSED  First\n\u{2713} PASSED  Second::low\n\u{2713} PASSED  functional.test.php::between",
    $groupedOutputText,
    'Class-based cases are grouped once under their class, with the conventional camel-case test prefix hidden.',
);
checkSame(1, substr_count($groupedOutputText, 'GroupedOutputTest'), 'Interleaved parallel results do not repeat a class heading.');

$failedGroupedOutputResult = new RunResult(
    [
        new TestResult('GroupedFailureTest::testText', TestStatus::Failed, 'Expected 2, got 1.'),
    ],
    planningErrors: [],
    durationMs: 0.0,
);
$failedGroupedOutputText = (new TextReporter())->report($failedGroupedOutputResult);
checkContains(
    "\u{2717} FAILED  GroupedFailureTest::testText\n        Expected 2, got 1.",
    $failedGroupedOutputText,
    'A grouped failure prints the exact identity needed for --id.',
);

// The end of the report must be sufficient when a reader keeps only its tail.
$tailResult = new RunResult(
    [
        new TestResult('TailTest::testBroken', TestStatus::Failed, 'Expected 2, got 1.', 1),
        new TestResult('TailTest::testFine', TestStatus::Passed, '', 1),
        new TestResult('TailTest::testLater', TestStatus::Skipped, 'not now'),
        new TestResult('TailTest::testEmpty', TestStatus::Risky, 'No assertion was executed.'),
    ],
    planningErrors: [['id' => 'TailTest::testUnplanned', 'message' => 'unknown resource']],
    durationMs: 1234.0,
    runtimeErrors: [['id' => '<worker-1>', 'message' => 'crashed']],
    expectedIds: ['TailTest::testGone'],
);
checkSame(<<<TEXT
    TailTest
    \u{2713} PASSED  Fine
    - SKIPPED Later
            not now

    \u{2717} FAILED  TailTest::testBroken
            Expected 2, got 1.
    ! RISKY   TailTest::testEmpty
            No assertion was executed.
    MISSING TailTest::testGone: planned case produced no result
    PLAN    TailTest::testUnplanned: unknown resource
    RUNTIME <worker-1>: crashed

    FAILED  4 tests: 1 passed, 1 failed, 1 risky, 1 skipped, 1 missing, 1 planning error, 1 runtime error, 2 assertions, 1.23 s (partial: --tests)

    TEXT, (new TextReporter())->report($tailResult, partial: ['--tests']), 'Every cause of failure is listed once, after the passing cases and just before the verdict.');

$verdict = static fn (RunResult $result): string => $result->summaryLine();
checkSame(
    'OK  2 tests, 3 assertions, 1.0 ms',
    $verdict(new RunResult([new TestResult('a', TestStatus::Passed, '', 1), new TestResult('b', TestStatus::Passed, '', 2)], [], 1.0)),
    'A fully passing verdict carries no zero counters.',
);
checkSame(
    'OK  2 tests: 1 passed, 1 skipped, 1 assertion, 1.0 ms',
    $verdict(new RunResult([new TestResult('a', TestStatus::Passed, '', 1), new TestResult('b', TestStatus::Skipped)], [], 1.0)),
    'A successful verdict still discloses skipped cases.',
);
checkSame(
    'FAILED  1 test: 1 passed, 1 planning error, 1 assertion, 1.0 ms',
    $verdict(new RunResult([new TestResult('a', TestStatus::Passed, '', 1)], [['id' => 'b', 'message' => 'invalid']], 1.0)),
    'A planning error is visible in the verdict even when every executed case passed.',
);
checkSame(
    'FAILED  2 tests: 2 passed, 1 duplicate result, 2 assertions, 1.0 ms',
    $verdict(new RunResult([new TestResult('a', TestStatus::Passed, '', 1), new TestResult('a', TestStatus::Passed, '', 1)], [], 1.0, expectedIds: ['a'])),
    'A duplicate result explains the failed verdict.',
);

$ambiguousOutputResult = new RunResult(
    [
        new TestResult('AmbiguousOutputTest::testFoo', TestStatus::Passed),
        new TestResult('AmbiguousOutputTest::Foo', TestStatus::Passed),
        new TestResult('AmbiguousOutputTest::testPrice::low', TestStatus::Passed),
        new TestResult('AmbiguousOutputTest::Price::high', TestStatus::Passed),
        new TestResult('AmbiguousOutputTest::testOnly::low', TestStatus::Passed),
        new TestResult('AmbiguousOutputTest::testOnly::high', TestStatus::Passed),
    ],
    planningErrors: [],
    durationMs: 0.0,
);
$ambiguousOutputText = (new TextReporter())->report($ambiguousOutputResult);
checkContains(
    "AmbiguousOutputTest\n\u{2713} PASSED  testFoo\n\u{2713} PASSED  Foo\n\u{2713} PASSED  testPrice::low\n\u{2713} PASSED  Price::high\n\u{2713} PASSED  Only::low\n\u{2713} PASSED  Only::high",
    $ambiguousOutputText,
    'Display-prefix normalization falls back to exact method labels when it would merge distinct methods.',
);

$diagnosticResult = new RunResult(
    results: [],
    planningErrors: [['id' => 'planned', 'message' => 'invalid plan']],
    durationMs: 0.0,
    runtimeErrors: [['id' => 'runtime', 'message' => 'worker failed']],
    expectedIds: ['missing'],
);
$coloredDiagnosticText = (new TextReporter(color: true))->report($diagnosticResult);
checkContains("\033[31mPLAN    planned: invalid plan\033[0m", $coloredDiagnosticText, 'TTY-enabled output colors planning errors red.');
checkContains("\033[31mRUNTIME runtime: worker failed\033[0m", $coloredDiagnosticText, 'TTY-enabled output colors runtime errors red.');
checkContains("\033[31mMISSING missing: planned case produced no result\033[0m", $coloredDiagnosticText, 'TTY-enabled output colors missing results red.');

$controlCaseId = "control.test.php::red\u{001B}[31m\nnext";
$controlResult = new RunResult(
    [new TestResult(
        $controlCaseId,
        TestStatus::Failed,
        "erase\u{001B}[2J null\u{0000} delete\u{007F}",
        location: "control.test.php\u{001B}:12",
    )],
    planningErrors: [["id" => "plan\u{001B}", 'message' => "bad\u{0007}plan"]],
    durationMs: 0.0,
    runtimeErrors: [["id" => "runtime\u{001B}", 'message' => "worker\u{0007}failed"]],
    expectedIds: ["missing\u{001B}"],
);
$previousBacktrackLimit = (string) ini_get('pcre.backtrack_limit');
// The low limit is intentional regression input for control escaping.
// @mago-expect lint:no-ini-set
ini_set('pcre.backtrack_limit', '1');

try {
    $controlText = (new TextReporter())->report($controlResult);
} finally {
    // Restoration intentionally uses the same process-local mechanism.
    // @mago-expect lint:no-ini-set
    ini_set('pcre.backtrack_limit', $previousBacktrackLimit);
}
checkContains("control.test.php::red\\u{001B}[31m\\u{000A}next", $controlText, 'Test identities render control characters visibly.');
checkContains("erase\\u{001B}[2J null\\u{0000} delete\\u{007F}", $controlText, 'Failure messages render C0 controls and DEL visibly.');
checkContains("PLAN    plan\\u{001B}: bad\\u{0007}plan", $controlText, 'Planning diagnostics render control characters visibly.');
checkContains("RUNTIME runtime\\u{001B}: worker\\u{0007}failed", $controlText, 'Runtime diagnostics render control characters visibly.');
checkContains("MISSING missing\\u{001B}: planned case produced no result", $controlText, 'Missing identities render control characters visibly.');
check(!str_contains($controlText, "\u{001B}"), 'Uncolored terminal output contains no raw escape character.');

$multilineControlResult = new RunResult(
    [new TestResult(
        'multiline.test.php::case',
        TestStatus::Failed,
        "first\nsecond\u{001B}",
    )],
    planningErrors: [],
    durationMs: 0.0,
);
$multilineControlText = (new TextReporter())->report($multilineControlResult);
checkContains("        first\n        second\\u{001B}", $multilineControlText, 'Failure-message line feeds remain report layout while other controls stay visible.');

$controlDefinition = new \Kaly\Tests\Definition\TestDefinition('plan control', null);
$controlPlan = new \Kaly\Tests\Planning\TestPlan(
    "plan.test.php::red\u{001B}",
    "plan.test.php\u{001B}",
    $controlDefinition,
    [new \Kaly\Tests\Planning\CasePlan(
        "plan.test.php::red\u{001B}",
        [],
        ["resource\u{001B}"],
        ["tag\u{001B}"],
    )],
    "skip\u{001B}",
);
$controlPlanText = (new \Kaly\Tests\Reporting\PlanReporter())->report(
    new PlanningResult([$controlPlan], [['id' => "plan\u{001B}", 'message' => "bad\u{0007}plan"]]),
);
checkContains("PLAN ERROR plan\\u{001B}: bad\\u{0007}plan", $controlPlanText, 'Plan errors render control characters visibly.');
checkContains("plan.test.php::red\\u{001B}", $controlPlanText, 'Plan identities render control characters visibly.');
checkContains("file: plan.test.php\\u{001B}", $controlPlanText, 'Plan file paths render control characters visibly.');
checkContains("tags: tag\\u{001B}", $controlPlanText, 'Plan tags render control characters visibly.');
checkContains("resources: resource\\u{001B}", $controlPlanText, 'Plan resources render control characters visibly.');
checkContains("skip: skip\\u{001B}", $controlPlanText, 'Plan skip reasons render control characters visibly.');
check(!str_contains($controlPlanText, "\u{001B}"), 'Plan output contains no raw escape character.');

// ---------------------------------------------------------------------------
// Slow-case and resource-cost reporting
// ---------------------------------------------------------------------------

$timingResult = new RunResult(
    [
        new TestResult(
            'timing.test.php::rows::b tie',
            TestStatus::Passed,
            durationMs: 20.0,
            acquisitionMs: 1.0,
            testMs: 18.0,
            cleanupMs: 1.0,
            workerId: 2,
        ),
        new TestResult(
            'timing.test.php::rows::large dataset',
            TestStatus::Passed,
            durationMs: 42.0,
            acquisitionMs: 2.0,
            testMs: 39.0,
            cleanupMs: 1.0,
            workerId: 1,
        ),
        new TestResult(
            'timing.test.php::rows::a tie',
            TestStatus::Passed,
            durationMs: 20.0,
            acquisitionMs: 1.0,
            testMs: 18.0,
            cleanupMs: 1.0,
            workerId: 2,
        ),
        new TestResult(
            'timing.test.php::medium case',
            TestStatus::Passed,
            durationMs: 10.0,
            acquisitionMs: 1.0,
            testMs: 8.0,
            cleanupMs: 1.0,
        ),
        new TestResult(
            'timing.test.php::small case',
            TestStatus::Passed,
            durationMs: 5.0,
            acquisitionMs: 1.0,
            testMs: 3.0,
            cleanupMs: 1.0,
        ),
        new TestResult(
            'timing.test.php::tiny case',
            TestStatus::Passed,
            durationMs: 1.0,
            acquisitionMs: 0.2,
            testMs: 0.6,
            cleanupMs: 0.2,
        ),
        new TestResult(
            'timing.test.php::never executed',
            TestStatus::Error,
            durationMs: 0.0,
            acquisitionMs: 0.0,
            testMs: 0.0,
            cleanupMs: 0.0,
        ),
    ],
    [],
    100.0,
    resourceStats: [
        'ZetaResource' => ['scope' => 'test', 'acquisitions' => 2, 'acquisitionMs' => 7.0, 'cleanupMs' => 5.0],
        'AlphaResource' => ['scope' => 'worker', 'acquisitions' => 1, 'acquisitionMs' => 8.0, 'cleanupMs' => 4.0],
        'BetaResource' => ['scope' => 'test', 'acquisitions' => 3, 'acquisitionMs' => 1.0, 'cleanupMs' => 1.0],
        'ZeroResource' => ['scope' => 'test', 'acquisitions' => 1, 'acquisitionMs' => 0.0, 'cleanupMs' => 0.0],
    ],
);

$defaultTimingText = (new TextReporter())->report($timingResult);
check(!str_contains($defaultTimingText, 'Slowest cases:'), 'The default threshold omits fast slow-case rows.');
check(!str_contains($defaultTimingText, 'Resource costs:'), 'The default threshold omits cheap resource-cost rows.');

$thresholdTimingText = (new TextReporter())->report($timingResult, slowestMs: 20);
checkContains('  20.0 ms timing.test.php::rows::a tie', $thresholdTimingText, 'The slow-case threshold is inclusive.');
check(!str_contains($thresholdTimingText, '  10.0 ms timing.test.php::medium case'), 'The slow-case threshold omits faster rows.');

$resourceThresholdText = (new TextReporter())->report($timingResult, slowestMs: 10);
checkContains('AlphaResource', $resourceThresholdText, 'The resource-cost threshold keeps costly resources.');
check(!str_contains($resourceThresholdText, 'BetaResource'), 'The resource-cost threshold omits cheap resources.');

check(!str_contains((new TextReporter())->report($timingResult, phases: ['testMs' => 1.0]), 'Phases:'), 'Phase timings are omitted without a performance section.');
checkContains(
    "cleanup 5.0 ms)\nPhases: selection 0.0 ms, discovery 0.0 ms, planning 0.0 ms, execution 0.0 ms (acquisition 0.0 ms, test 1.0 ms, cleanup 0.0 ms)\n\n",
    (new TextReporter())->report($timingResult, slowestMs: 10, phases: ['testMs' => 1.0]),
    'Phase timings close the performance sections.',
);

$timingText = (new TextReporter())->report($timingResult, slowestMs: 0);
checkContains('Slowest cases:', $timingText, 'The text report contains a slow-case section.');
$slowStart = strpos($timingText, "Slowest cases:\n");
check(is_int($slowStart), 'The slow-case section start can be isolated.');
$slowSection = substr($timingText, $slowStart + strlen("Slowest cases:\n"));
$resourceStart = strpos($slowSection, 'Resource costs:');
check(is_int($resourceStart), 'The resource-cost section separates slow cases.');
$slowSection = substr($slowSection, 0, $resourceStart);
checkSame(<<<'TEXT'
  42.0 ms timing.test.php::rows::large dataset (acquisition 2.0 ms, test 39.0 ms, cleanup 1.0 ms)
  20.0 ms timing.test.php::rows::a tie (acquisition 1.0 ms, test 18.0 ms, cleanup 1.0 ms)
  20.0 ms timing.test.php::rows::b tie (acquisition 1.0 ms, test 18.0 ms, cleanup 1.0 ms)
  10.0 ms timing.test.php::medium case (acquisition 1.0 ms, test 8.0 ms, cleanup 1.0 ms)
  5.0 ms timing.test.php::small case (acquisition 1.0 ms, test 3.0 ms, cleanup 1.0 ms)
TEXT, rtrim($slowSection, "\n"), 'Slow cases use exact deterministic ordering, identities and phase durations.');

$resourceSection = substr($timingText, (int) strpos($timingText, "Resource costs:\n") + strlen("Resource costs:\n"));
$summaryStart = strpos($resourceSection, "\n\n");
check(is_int($summaryStart), 'A blank line terminates the performance sections.');
$resourceSection = substr($resourceSection, 0, $summaryStart);
checkSame(<<<'TEXT'
  12.0 ms AlphaResource (worker scope, 1 acquisition, acquisition 8.0 ms, cleanup 4.0 ms)
  12.0 ms ZetaResource (test scope, 2 acquisitions, acquisition 7.0 ms, cleanup 5.0 ms)
  2.0 ms BetaResource (test scope, 3 acquisitions, acquisition 1.0 ms, cleanup 1.0 ms)
TEXT, rtrim($resourceSection, "\n"), 'Resource costs use deterministic ordering and compact aggregate durations.');

$limitedText = (new TextReporter())->report($timingResult, slowest: 2, slowestMs: 0);
checkContains('  20.0 ms timing.test.php::rows::a tie', $limitedText, 'The configured limit keeps the first tie.');
check(!str_contains($limitedText, '  20.0 ms timing.test.php::rows::b tie'), 'The configured limit truncates slow cases.');
check(!str_contains($limitedText, 'BetaResource'), 'The configured limit truncates resource costs.');

$disabledText = (new TextReporter())->report($timingResult, slowest: 0, slowestMs: 0);
check(!str_contains($disabledText, 'Slowest cases:'), '--slowest=0 disables slow-case reporting.');
check(!str_contains($disabledText, 'Resource costs:'), '--slowest=0 disables resource-cost reporting.');

$noExecutedResult = new RunResult(
    [
        new TestResult(
            'timing.test.php::never executed only',
            TestStatus::Error,
            durationMs: 0.0,
            acquisitionMs: 0.0,
            testMs: 0.0,
        ),
    ],
    [],
    100.0,
    resourceStats: [
        'ZeroResource' => ['scope' => 'test', 'acquisitions' => 1, 'acquisitionMs' => 0.0, 'cleanupMs' => 0.0],
    ],
);
$noExecutedText = (new TextReporter())->report($noExecutedResult, slowestMs: 0);
check(!str_contains($noExecutedText, 'Slowest cases:'), 'Never-executed cases do not create a slow-case section.');
check(!str_contains($noExecutedText, 'Resource costs:'), 'Zero-cost resource statistics do not create a resource section.');

// ---------------------------------------------------------------------------
// Guaranteed conditions
// ---------------------------------------------------------------------------

$ensureCode = <<<'PHP'
return [
    \Kaly\Tests\test('ensure passes', function (): void {
        \Kaly\Tests\ensure(true);
    }),
    \Kaly\Tests\test('ensure fails with the default reason', function (): void {
        $value = null;
        \Kaly\Tests\ensure($value !== null);
    }),
    \Kaly\Tests\test('ensure fails with a custom message', function (): void {
        \Kaly\Tests\ensure(false, 'Booking must succeed');
    }),
];
PHP;

[, $ensureResult] = runCode($ensureCode, ResourceDefinitions::create());
$ensured = [];
foreach ($ensureResult->results as $case) {
    $ensured[$case->id] = $case;
}

checkSame(TestStatus::Passed, $ensured['test.test.php::ensure passes']->status, 'A true condition passes.');
checkSame(1, $ensured['test.test.php::ensure passes']->assertions, 'A passing condition counts as one assertion.');
checkSame(TestStatus::Failed, $ensured['test.test.php::ensure fails with the default reason']->status, 'A false condition is a failed assertion.');
checkContains(
    'Expected condition to be true.',
    $ensured['test.test.php::ensure fails with the default reason']->message,
    'A false condition without a message uses the default reason.',
);
checkSame(
    'Booking must succeed',
    $ensured['test.test.php::ensure fails with a custom message']->message,
    'A custom message becomes the failure reason.',
);
check(
    preg_match('#test\.test\.php:\d+$#', (string) $ensured['test.test.php::ensure fails with the default reason']->location) === 1,
    'A condition failure points at the test line, not at the engine.',
);
checkSame(1, $ensured['test.test.php::ensure fails with the default reason']->assertions, 'A failed condition is still counted.');

// ---------------------------------------------------------------------------
// External checks
// ---------------------------------------------------------------------------

$checkCode = <<<'PHP'
return [
    \Kaly\Tests\test('external check passes', function (): void {
        \Kaly\Tests\check('the document is valid', function (): void {
        });
    }),
    \Kaly\Tests\test('external check fails', function (): void {
        \Kaly\Tests\check('the document matches the contract', function (): void {
            throw new \Kaly\Tests\Assertion\CheckFailure('body does not match');
        });
    }),
    \Kaly\Tests\test('external check errors', function (): void {
        \Kaly\Tests\check('the document matches the contract', function (): void {
            throw new \RuntimeException('the validator crashed');
        });
    }),
    \Kaly\Tests\test('external check with an inner assertion', function (): void {
        \Kaly\Tests\check('the document matches the contract', function (): void {
            \Kaly\Tests\expect(1)->toBe(2);
        });
    }),
];
PHP;

[, $checkResult] = runCode($checkCode, ResourceDefinitions::create());
$checks = [];
foreach ($checkResult->results as $case) {
    $checks[$case->id] = $case;
}

checkSame(TestStatus::Passed, $checks['test.test.php::external check passes']->status, 'An external check passes.');
checkSame(1, $checks['test.test.php::external check passes']->assertions, 'An external check counts as one assertion.');
checkSame(TestStatus::Failed, $checks['test.test.php::external check fails']->status, 'A CheckFailure is a failed assertion.');
checkContains(
    'the document matches the contract: body does not match',
    $checks['test.test.php::external check fails']->message,
    'The check description is the failure context.',
);
check(
    preg_match('#test\.test\.php:\d+$#', (string) $checks['test.test.php::external check fails']->location) === 1,
    'A check failure points at the test line, not at the adapter.',
);
checkSame(TestStatus::Error, $checks['test.test.php::external check errors']->status, 'Another exception stays an execution error.');
checkSame(1, $checks['test.test.php::external check errors']->assertions, 'A failed external check is still counted.');
checkSame(TestStatus::Failed, $checks['test.test.php::external check with an inner assertion']->status, 'An assertion failure traverses check().');
checkSame(2, $checks['test.test.php::external check with an inner assertion']->assertions, 'The check and its inner assertion are counted.');

// ---------------------------------------------------------------------------
// Dynamic skip
// ---------------------------------------------------------------------------

$dynamicSkipCode = <<<'PHP'
return [
    \Kaly\Tests\test('body skip', function (): void {
        \Kaly\Tests\skip('requires row-level locking');
    }),
    \Kaly\Tests\test('acquisition skip', function (\Kaly\Tests\Smoke\SkippingResource $resource): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    }),
    \Kaly\Tests\test('skip then cleanup failure', function (\Kaly\Tests\Smoke\CleanupFailing $resource): void {
        \Kaly\Tests\skip('done here');
    }),
    \Kaly\Tests\test('skip without reason', function (): void {
        \Kaly\Tests\skip('   ');
    }),
];
PHP;

$skipResources = resources()
    ->factory(SkippingResource::class, static fn (): SkippingResource => new SkippingResource());
[, $skipResult] = runCode($dynamicSkipCode, $skipResources);
$skipCases = [];
foreach ($skipResult->results as $case) {
    $skipCases[$case->id] = $case;
}

checkSame(TestStatus::Skipped, $skipCases['test.test.php::body skip']->status, 'A dynamic skip is skipped.');
checkSame('requires row-level locking', $skipCases['test.test.php::body skip']->message, 'A dynamic skip keeps its reason.');
checkSame(TestStatus::Error, $skipCases['test.test.php::acquisition skip']->status, 'A skip during acquisition is an error.');
checkContains(
    'not allowed during resource acquisition',
    $skipCases['test.test.php::acquisition skip']->message,
    'The acquisition skip exclusion is explicit.',
);
checkSame(TestStatus::Error, $skipCases['test.test.php::skip then cleanup failure']->status, 'A cleanup failure wins over a skip.');
checkSame(TestStatus::Error, $skipCases['test.test.php::skip without reason']->status, 'A skip without a reason is an error.');

// ---------------------------------------------------------------------------
// Resource lifecycle
// ---------------------------------------------------------------------------

Tracked::reset();
[, $lazyResult] = runCode(
    'return [\Kaly\Tests\test("pure", function (): void { \Kaly\Tests\expect(1)->toBe(1); })];',
    resources(),
);
checkSame(0, Tracked::$constructed, 'An unused resource is never constructed.');
checkSame(TestStatus::Passed, $lazyResult->results[0]->status, 'A pure test passes without touching resources.');

Tracked::reset();
[, $failureResult] = runCode(
    'return [\Kaly\Tests\test("fails", function (\Kaly\Tests\Smoke\Tracked $tracked): void { \Kaly\Tests\expect(1)->toBe(2); })];',
    resources(),
);
checkSame(TestStatus::Failed, $failureResult->results[0]->status, 'A failing test with a resource fails normally.');
checkSame(1, Tracked::$released, 'Resources are released after a failed assertion.');

Tracked::reset();
[, $dependentResult] = runCode(
    'return [\Kaly\Tests\test("dependent", function (\Kaly\Tests\Smoke\Dependent $dependent): void { \Kaly\Tests\expect($dependent->tracked->id)->toBe(1); })];',
    resources(),
);
checkSame(TestStatus::Passed, $dependentResult->results[0]->status, 'A transitive dependency is resolved.');
checkSame(['dependent', 'tracked'], Tracked::$releaseOrder, 'Resources are released in reverse acquisition order.');

Tracked::reset();
[, $partialResult] = runCode(
    'return [\Kaly\Tests\test("partial", function (\Kaly\Tests\Smoke\Tracked $tracked, \Kaly\Tests\Smoke\FailingResource $failing): void {})];',
    resources(),
);
checkSame(TestStatus::Error, $partialResult->results[0]->status, 'A failed acquisition is an error.');
check(str_contains($partialResult->results[0]->message, 'factory failed'), 'The acquisition error is reported.');
checkSame(1, Tracked::$released, 'Resources already acquired are released after a partial failure.');

$wrongTypeResources = ResourceDefinitions::create()
    ->factory(WrongTypeResource::class, static fn (): object => new \stdClass());
[, $wrongType] = runCode(
    'return [\Kaly\Tests\test("wrong", function (\Kaly\Tests\Smoke\WrongTypeResource $resource): void {})];',
    $wrongTypeResources,
);
checkSame(TestStatus::Error, $wrongType->results[0]->status, 'A factory returning the wrong type is an error.');
check(str_contains($wrongType->results[0]->message, 'Factory for resource'), 'The wrong factory is named.');
check(str_contains($wrongType->results[0]->message, 'stdClass'), 'The returned type is reported.');

[, $cleanupResult] = runCode(
    'return [\Kaly\Tests\test("cleanup", function (\Kaly\Tests\Smoke\CleanupFailing $resource): void { \Kaly\Tests\expect(1)->toBe(1); })];',
    resources(),
);
checkSame(TestStatus::Error, $cleanupResult->results[0]->status, 'A cleanup failure turns a passing test into an error.');
check(str_contains($cleanupResult->results[0]->message, 'cleanup failed'), 'The cleanup failure is reported.');

$assertingResources = ResourceDefinitions::create()
    ->factory(AssertingResource::class, static fn (): AssertingResource => new AssertingResource());
[, $factoryAssertion] = runCode(
    'return [\Kaly\Tests\test("empty", function (\Kaly\Tests\Smoke\AssertingResource $resource): void {})];',
    $assertingResources,
);
checkSame(TestStatus::Risky, $factoryAssertion->results[0]->status, 'A factory assertion does not make an empty test pass.');
checkSame(0, $factoryAssertion->results[0]->assertions, 'Only assertions from the test body are counted.');

Tracked::reset();
[, $isolationResult] = runCode(<<<'PHP'
return [
    \Kaly\Tests\test('isolated', function (\Kaly\Tests\Smoke\Tracked $tracked, int $expected): void {
        \Kaly\Tests\expect($tracked->id)->toBe($expected);
    })
        ->with(['expected' => 1])
        ->with(['expected' => 2]),
];
PHP, resources());
checkSame(2, count($isolationResult->results), 'Each dataset case is executed.');
checkSame(TestStatus::Passed, $isolationResult->results[0]->status, 'The first dataset case gets a fresh resource.');
checkSame(TestStatus::Passed, $isolationResult->results[1]->status, 'The second dataset case gets a fresh resource.');
checkSame(2, Tracked::$constructed, 'Each dataset case constructs its own resource.');

// ---------------------------------------------------------------------------
// Worker scope
// ---------------------------------------------------------------------------

WorkerResource::reset();
PerCaseResource::reset();
[, $sharedResult] = runCode(<<<'PHP'
return [
    \Kaly\Tests\test('first', function (\Kaly\Tests\Smoke\PerCaseResource $case): void {
        \Kaly\Tests\expect($case->id)->toBe(1);
        \Kaly\Tests\expect($case->worker->id)->toBe(1);
    }),
    \Kaly\Tests\test('second', function (\Kaly\Tests\Smoke\PerCaseResource $case): void {
        \Kaly\Tests\expect($case->id)->toBe(2);
        \Kaly\Tests\expect($case->worker->id)->toBe(1);
    }),
];
PHP, workerResources());
checkSame(2, count($sharedResult->results), 'Two worker-scope cases are reported.');
checkSame(TestStatus::Passed, $sharedResult->results[0]->status, 'The first case sharing a worker passes.');
checkSame(TestStatus::Passed, $sharedResult->results[1]->status, 'The second case sharing a worker passes.');
checkSame(1, WorkerResource::$constructed, 'A worker resource is constructed once for the run.');
checkSame(2, PerCaseResource::$constructed, 'A test resource is constructed for every case.');
checkSame(2, PerCaseResource::$released, 'Every test resource is released after its case.');
checkSame(1, WorkerResource::$released, 'The worker resource is released once at the end of the run.');
checkSame(['case', 'case', 'worker'], WorkerResource::$releaseOrder, 'Test resources are released before the worker resource.');
checkSame([WorkerResource::class], $sharedResult->workerResources, 'The run reports the worker resources it acquired.');

WorkerResource::reset();
PerCaseResource::reset();
[, $workerDataset] = runCode(<<<'PHP'
return [
    \Kaly\Tests\test('dataset', function (\Kaly\Tests\Smoke\PerCaseResource $case, int $expected): void {
        \Kaly\Tests\expect($case->id)->toBe($expected);
    })
        ->with(['expected' => 1])
        ->with(['expected' => 2]),
];
PHP, workerResources());
checkSame(2, count($workerDataset->results), 'Each worker-backed dataset case is executed.');
checkSame(2, PerCaseResource::$constructed, 'Each dataset case gets its own test resource.');
checkSame(1, WorkerResource::$constructed, 'Dataset cases share one worker resource.');

WorkerResource::reset();
WorkerDependent::reset();
[, $workerChain] = runCode(
    'return [\Kaly\Tests\test("chain", function (\Kaly\Tests\Smoke\WorkerDependent $dependent): void { \Kaly\Tests\expect($dependent->worker->id)->toBe(1); })];',
    workerResources(),
);
checkSame(TestStatus::Passed, $workerChain->results[0]->status, 'A worker resource may depend on another worker resource.');
checkSame(1, WorkerDependent::$released, 'The dependent worker resource is released.');
checkSame(['worker-dependent', 'worker'], WorkerResource::$releaseOrder, 'Worker resources are released in reverse acquisition order.');

planError(
    'return [\Kaly\Tests\test("inverse", function (\Kaly\Tests\Smoke\WorkerNeedsTest $worker): void {})];',
    workerResources(),
    'cannot depend on a test resource',
);

[, $workerCleanup] = runCode(
    'return [\Kaly\Tests\test("cleanup", function (\Kaly\Tests\Smoke\WorkerCleanupFailing $worker): void { \Kaly\Tests\expect(1)->toBe(1); })];',
    workerResources(),
);
checkSame(TestStatus::Passed, $workerCleanup->results[0]->status, 'The case itself passes when worker cleanup fails.');
checkSame(1, count($workerCleanup->runtimeErrors), 'A worker cleanup failure is a run-level error.');
check(str_contains($workerCleanup->runtimeErrors[0]['message'], 'Worker cleanup failed'), 'The worker cleanup failure is reported.');
check(!$workerCleanup->isSuccessful(), 'A worker cleanup failure makes the run unsuccessful.');

WorkerResource::reset();
PerCaseResource::reset();
[, $brokenWorker] = runCode(<<<'PHP'
return [
    \Kaly\Tests\test('broken', function (\Kaly\Tests\Smoke\BrokenWorker $worker): void {}),
    \Kaly\Tests\test('later', function (\Kaly\Tests\Smoke\PerCaseResource $case): void {
        \Kaly\Tests\expect($case->id)->toBe(1);
    }),
];
PHP, workerResources());
checkSame(TestStatus::Error, $brokenWorker->results[0]->status, 'A failed worker acquisition is an error.');
checkSame(1, WorkerResource::$constructed, 'The worker dependency is constructed before the failure.');
checkSame(1, WorkerResource::$released, 'Worker resources acquired before the failure are released.');
checkSame(TestStatus::Error, $brokenWorker->results[1]->status, 'A later case refuses an invalidated worker scope.');
check(str_contains($brokenWorker->results[1]->message, 'invalidated'), 'The later case reports the invalidation.');
checkSame(0, PerCaseResource::$constructed, 'The later case never builds a test resource on an invalidated scope.');

$invalidationProbe = ResourceContainer::worker(workerResources());
check($invalidationProbe->has(WorkerResource::class), 'An intact worker scope advertises an available worker resource.');
try {
    $invalidationProbe->get(BrokenWorker::class);
    check(false, 'The direct invalidation probe fails worker acquisition.');
} catch (\Throwable $exception) {
    check(str_contains($exception->getMessage(), 'worker factory failed'), 'The direct invalidation probe preserves the acquisition failure.');
}
check(!$invalidationProbe->has(WorkerResource::class), 'An invalidated worker scope does not advertise unavailable resources.');

[, $brokenWorkerCleanup] = runCode(
    'return [\Kaly\Tests\test("broken cleanup", function (\Kaly\Tests\Smoke\BrokenWorkerOnCleanup $worker): void {})];',
    workerResources(),
);
checkSame(TestStatus::Error, $brokenWorkerCleanup->results[0]->status, 'A failed worker acquisition with failing cleanup is an error.');
check(str_contains($brokenWorkerCleanup->results[0]->message, 'broken worker factory failed'), 'The acquisition error stays primary.');
checkSame(1, count($brokenWorkerCleanup->runtimeErrors), 'The deferred worker cleanup failure is a run-level error.');
check(str_contains($brokenWorkerCleanup->runtimeErrors[0]['message'], 'worker cleanup failed'), 'The partial worker cleanup failure is not omitted.');

$originalDefinition = \Kaly\Tests\test('original', static fn(): null => null);
$definitions = [$originalDefinition];
checkSame(
    $definitions,
    \Kaly\Tests\skipIf(false, 'unused', $definitions),
    'A false skip condition preserves the definitions.',
);
[$skippedDefinition] = \Kaly\Tests\skipIf(true, 'later', $definitions);
checkSame(null, $originalDefinition->skipReason, 'Conditional skips leave the input definitions untouched.');
checkSame('later', $skippedDefinition->skipReason, 'The copied definition uses the supplied reason.');

foreach (['name', 'cases', 'testClass', 'declaringClass', 'testMethod', 'skipReason', 'declarationFile', 'declarationLine'] as $definitionProperty) {
    $property = new \ReflectionProperty($originalDefinition, $definitionProperty);
    check($property->isPublic(), 'TestDefinition::$' . $definitionProperty . ' is publicly readable.');
    check($property->isPrivateSet(), 'TestDefinition::$' . $definitionProperty . ' is not externally writable.');
}

WorkerResource::reset();
[, $workerSkipped] = runCode(<<<'PHP'
    return \Kaly\Tests\skipIf(true, 'later', [
        \Kaly\Tests\test('skipped resource', static function (\Kaly\Tests\Smoke\WorkerResource $worker): void {}),
        \Kaly\Tests\test('skipped dataset', static function (int $value): void {
            \Kaly\Tests\expect($value)->toBe(1);
        })->withNamed('one', [1]),
    ]);
    PHP, workerResources());
checkSame(TestStatus::Skipped, $workerSkipped->results[0]->status, 'A skipped worker-backed test is skipped.');
checkSame(TestStatus::Skipped, $workerSkipped->results[1]->status, 'The composed skip reaches each definition.');
checkSame(
    'test.test.php::skipped dataset::one',
    $workerSkipped->results[1]->id,
    'A skipped dataset keeps its case identity.',
);
checkSame(0, WorkerResource::$constructed, 'A skipped test never acquires a worker resource.');

$workerDocument = (new JsonReporter())->document($sharedResult, [], null);
checkSame([WorkerResource::class], $workerDocument['workerResources'], 'The JSON report lists worker resources.');
checkSame([], $workerDocument['runtimeErrors'], 'The JSON report carries runtime errors.');

WorkerResource::reset();
[, $compromisedWorker] = runCode(<<<'PHP'
return [
    \Kaly\Tests\test('cleanup fails', function (\Kaly\Tests\Smoke\CleanupFailing $resource): void {
        \Kaly\Tests\expect(1)->toBe(1);
    }),
    \Kaly\Tests\test('worker is refused', function (\Kaly\Tests\Smoke\WorkerResource $worker): void {
        \Kaly\Tests\expect($worker->id)->toBe(1);
    }),
    \Kaly\Tests\test('pure still runs', function (): void {
        \Kaly\Tests\expect(1)->toBe(1);
    }),
];
PHP, workerResources());
checkSame(TestStatus::Error, $compromisedWorker->results[0]->status, 'A test cleanup failure is an error.');
check(str_contains($compromisedWorker->results[0]->message, 'cleanup failed'), 'The test cleanup failure is reported.');
checkSame(TestStatus::Error, $compromisedWorker->results[1]->status, 'A worker resource is refused after a test cleanup failure.');
check(str_contains($compromisedWorker->results[1]->message, 'invalidated after a test cleanup failure'), 'The worker invalidation is reported.');
checkSame(TestStatus::Passed, $compromisedWorker->results[2]->status, 'A pure case still runs after the worker is invalidated.');
checkSame(0, WorkerResource::$constructed, 'No worker resource is acquired after a test cleanup failure.');
check(!$compromisedWorker->isSuccessful(), 'A test cleanup failure makes the run unsuccessful.');

// ---------------------------------------------------------------------------
// Runtime outside the runner
// ---------------------------------------------------------------------------

Tracked::reset();
$runtime = new Runtime(resources());
$runtimeId = $runtime->invoke(static fn (Tracked $tracked): int => $tracked->id);
checkSame(1, $runtimeId, 'Runtime invokes a callable with a resource.');
checkSame(1, Tracked::$released, 'Runtime releases resources after invocation.');

try {
    $runtime->invoke(static function (Tracked $tracked): void {
        throw new RuntimeException('runtime boom');
    });
    check(false, 'Runtime should propagate the callable exception.');
} catch (RuntimeException $exception) {
    checkSame('runtime boom', $exception->getMessage(), 'Runtime propagates the original exception.');
}

checkSame(2, Tracked::$released, 'Runtime releases resources even when the callable throws.');

WorkerResource::reset();
PerCaseResource::reset();
$workerRuntime = new Runtime(workerResources());
$runtimeWorkerId = $workerRuntime->invoke(static fn (PerCaseResource $case): int => $case->worker->id);
checkSame(1, $runtimeWorkerId, 'Runtime resolves a test resource composed on a worker resource.');
checkSame(1, WorkerResource::$constructed, 'Runtime builds its own worker scope.');
checkSame(1, WorkerResource::$released, 'Runtime releases the worker scope.');
checkSame(1, PerCaseResource::$released, 'Runtime releases the test resource.');
$workerRuntime->invoke(static fn (PerCaseResource $case): int => $case->id);
checkSame(2, WorkerResource::$constructed, 'Each Runtime invocation gets a fresh worker scope.');

try {
    $workerRuntime->invoke(static function (PerCaseResource $case): void {
        throw new RuntimeException('worker runtime boom');
    });
    check(false, 'Runtime should propagate an exception thrown by a worker-backed callable.');
} catch (RuntimeException $exception) {
    checkSame('worker runtime boom', $exception->getMessage(), 'Runtime propagates the worker-backed exception.');
}

checkSame(3, WorkerResource::$released, 'Runtime releases the worker scope when the callable throws.');
checkSame(3, PerCaseResource::$released, 'Runtime releases the test resource when the callable throws.');

WorkerResource::reset();
PerCaseResource::reset();

try {
    $workerRuntime->invoke(static function (PerCaseResource $case, BrokenWorker $broken): void {});
    check(false, 'Runtime should propagate the failed worker acquisition.');
} catch (RuntimeException $exception) {
    checkSame('worker factory failed', $exception->getMessage(), 'The failed worker acquisition remains the primary error.');
}

checkSame(1, PerCaseResource::$released, 'Runtime cleans up the active test resource after a later worker acquisition fails.');
checkSame(1, WorkerResource::$released, 'Runtime still releases the worker dependency.');
checkSame(['case', 'worker'], WorkerResource::$releaseOrder, 'Runtime releases test resources before their worker dependencies.');

try {
    $runtime->invoke(static fn (\Kaly\Tests\Smoke\Unknown $unknown): null => null);
    check(false, 'Runtime should reject an invalid signature with a documented exception.');
} catch (ResourceException $exception) {
    check(str_contains($exception->getMessage(), 'not a registered resource'), 'Runtime reports the invalid resource.');
}

$cleanupRuntime = new Runtime(workerResources());

try {
    $cleanupRuntime->invoke(static function (WorkerCleanupFailing $worker, CleanupFailing $cleanup): void {
        throw new RuntimeException('runtime primary boom');
    });
    check(false, 'Runtime should report a failed invocation with cleanup errors.');
} catch (ResourceException $exception) {
    check(str_contains($exception->getMessage(), 'runtime primary boom'), 'The primary error leads the aggregated message.');
    check(str_contains($exception->getMessage(), 'Test cleanup failed'), 'The test cleanup failure is reported.');
    check(str_contains($exception->getMessage(), 'Worker cleanup failed'), 'The worker cleanup failure is reported.');
    checkSame('runtime primary boom', $exception->getPrevious()?->getMessage(), 'The primary error remains the previous exception.');
}

// ---------------------------------------------------------------------------
// Example safety
// ---------------------------------------------------------------------------

PostgresConnection::assertDisposable('pgsql:host=127.0.0.1;port=5432;dbname=kaly_tests', false);
check(true, 'A disposable PostgreSQL database name is accepted.');

try {
    PostgresConnection::assertDisposable('pgsql:host=127.0.0.1;port=5432;dbname=production', false);
    check(false, 'A non-disposable PostgreSQL database is refused.');
} catch (ResourceException $exception) {
    check(str_contains($exception->getMessage(), 'Refusing'), 'The PostgreSQL guard refuses a non-disposable database.');
}

try {
    PostgresConnection::assertDisposable('pgsql:host=127.0.0.1;port=5432', false);
    check(false, 'A PostgreSQL DSN without dbname is refused.');
} catch (ResourceException $exception) {
    check(str_contains($exception->getMessage(), 'dbname'), 'The PostgreSQL guard requires an inspectable database name.');
}

// ---------------------------------------------------------------------------
// Result accounting
// ---------------------------------------------------------------------------

$complete = new RunResult(
    [new TestResult('a', TestStatus::Passed, '', 1)],
    [],
    0.0,
    [],
    [],
    ['a'],
);
check($complete->isComplete(), 'A result covers every expected id.');
checkSame([], $complete->missingIds(), 'A complete result has no missing ids.');
check($complete->isSuccessful(), 'A complete passing result is successful.');

$incomplete = new RunResult(
    [new TestResult('a', TestStatus::Passed, '', 1)],
    [],
    0.0,
    [],
    [],
    ['a', 'b'],
);
check(!$incomplete->isComplete(), 'A missing result makes the run incomplete.');
checkSame(['b'], $incomplete->missingIds(), 'The missing id is reported.');
check(!$incomplete->isSuccessful(), 'An incomplete run is not successful.');
$incompleteDocument = (new \Kaly\Tests\Reporting\JsonReporter())->document($incomplete, []);
checkSame(false, $incompleteDocument['complete'] ?? null, 'The JSON report exposes an incomplete result.');
checkSame(false, $incompleteDocument['successful'] ?? null, 'The JSON report exposes an unsuccessful incomplete run.');
checkContains('MISSING b', (new TextReporter())->report($incomplete), 'The text report lists the missing case.');

$duplicate = new RunResult(
    [
        new TestResult('a', TestStatus::Passed, '', 1),
        new TestResult('a', TestStatus::Passed, '', 1),
    ],
    [],
    0.0,
    [],
    [],
    ['a'],
);
check(!$duplicate->isComplete(), 'A duplicate result id makes the run incomplete.');

// ---------------------------------------------------------------------------
// CLI integration
// ---------------------------------------------------------------------------

$plan = cli(['plan', '--tests=examples/resources']);
checkSame(0, $plan['exit'], 'CLI plan exits successfully.');
check(str_contains($plan['stdout'], 'Price includes VAT'), 'CLI plan lists definitions.');

$temporal = cli(['--tests=examples/invitations', '--workers=2']);
checkSame(0, $temporal['exit'], 'The temporal invitation example succeeds in parallel workers. ' . $temporal['stderr']);
check(str_contains($temporal['stdout'], 'InvitationExpiresAfterSevenDays'), 'The temporal example advances the composed test clock.');

$planJsonPath = tempnam(sys_get_temp_dir(), 'kaly-plan-') . '.json';
$planJsonRun = cli(['plan', '--tests=examples/resources', '--json=' . $planJsonPath]);
checkSame(0, $planJsonRun['exit'], 'CLI plan --json exits successfully.');
$planJson = json_decode((string) file_get_contents($planJsonPath), true);
$clockFactory = $planJson['resourceFactories'][\Kaly\Tests\Resource\TestClock::class] ?? null;
checkSame('closure', $clockFactory['kind'] ?? null, 'Plan JSON exposes the factory provenance kind.');
check(str_ends_with(str_replace('\\', '/', (string) ($clockFactory['file'] ?? '')), 'examples/resources/resources.php'), 'Plan JSON locates the factory declaration file.');
check(is_int($clockFactory['line'] ?? null), 'Plan JSON locates the factory declaration line.');
checkSame([], $clockFactory['dependencies'] ?? null, 'Plan JSON exposes empty factory dependencies.');
if (is_file($planJsonPath)) {
    unlink($planJsonPath);
}

$fccDirectory = fixture(<<<'PHP'
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class FccResourceFixture extends TestCase
{
    public function testUsesFccResource(\Kaly\Tests\Smoke\Tracked $tracked): void
    {
        expect($tracked)->toBeInstanceOf(\Kaly\Tests\Smoke\Tracked::class);
    }
}
PHP, 'FccResourceTest.php');
file_put_contents($fccDirectory . '/providers.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\Smoke\Tracked;

final class FccProviders
{
    public static function tracked(): Tracked
    {
        return Tracked::create();
    }
}
PHP);
file_put_contents($fccDirectory . '/resources.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Smoke\Tracked;

require_once __DIR__ . '/providers.php';

return ResourceDefinitions::create()
    ->factory(Tracked::class, FccProviders::tracked(...))
    ->factory(BrokenWorker::class, fn (?Tracked $tracked): BrokenWorker => new BrokenWorker());
PHP);
$fccPlanPath = tempnam(sys_get_temp_dir(), 'kaly-fcc-plan-') . '.json';
$fccPlan = cli(['plan', '--tests=' . $fccDirectory, '--json=' . $fccPlanPath]);
checkSame(0, $fccPlan['exit'], 'A first-class callable factory is accepted without widening the registration API.');
$fccPlanJson = json_decode((string) file_get_contents($fccPlanPath), true);
$trackedFactory = $fccPlanJson['resourceFactories'][\Kaly\Tests\Smoke\Tracked::class] ?? null;
checkSame('method', $trackedFactory['kind'] ?? null, 'A first-class callable factory keeps its target method provenance.');
checkSame('tracked', $trackedFactory['method'] ?? null, 'A first-class callable factory exposes its target method name.');
checkSame('FccProviders', $trackedFactory['declaringClass'] ?? null, 'A first-class callable factory exposes its declaring class.');
check(str_ends_with(str_replace('\\', '/', (string) ($trackedFactory['file'] ?? '')), '/providers.php'), 'The factory provenance file is the method declaration file.');
check(is_array($trackedFactory) && array_key_exists('error', $trackedFactory) && $trackedFactory['error'] === null, 'A valid factory exposes a null validation error.');
checkSame([], $trackedFactory['dependencies'] ?? null, 'A valid zero-dependency factory exposes an empty dependency list.');
$invalidFactory = $fccPlanJson['resourceFactories'][\BrokenWorker::class] ?? null;
check(is_array($invalidFactory) && array_key_exists('dependencies', $invalidFactory) && $invalidFactory['dependencies'] === null, 'An invalid factory exposes null dependencies rather than a misleading empty list.');
check(is_string($invalidFactory['error'] ?? null) && str_contains((string) $invalidFactory['error'], 'nullable'), 'An invalid factory exposes its validation error.');
if (is_file($fccPlanPath)) {
    unlink($fccPlanPath);
}

$explicitRun = cli(['run', '--tests=examples/resources']);
checkSame(0, $explicitRun['exit'], 'The explicit run command executes successfully.');
$legacyPlan = cli(['--plan']);
checkSame(2, $legacyPlan['exit'], 'The removed --plan mode flag is rejected.');
foreach (['catalog', '--catalog=docs/catalog.md', '--no-catalog'] as $removedCatalogArgument) {
    checkSame(2, cli([$removedCatalogArgument])['exit'], 'The removed catalog surface is rejected: ' . $removedCatalogArgument);
}
$legacyMutation = cli(['--mutate=src/Price.php:1']);
checkSame(2, $legacyMutation['exit'], 'The removed --mutate mode flag is rejected with a command diagnostic.');
check(str_contains($legacyMutation['stderr'], 'mutate FILE:LINE'), 'The mutation diagnostic names the mutate command.');

$without = cli(['plan', '--tests=examples/resources', '--without=database']);
checkSame(0, $without['exit'], 'CLI --without exits successfully.');
check(str_contains($without['stdout'], 'Price includes VAT'), 'CLI --without keeps unrelated tests.');
check(!str_contains($without['stdout'], 'Repository returns active users'), 'CLI --without excludes tagged tests.');

$filterRoot = sys_get_temp_dir() . '/kaly-filter-' . bin2hex(random_bytes(6));
mkdir($filterRoot . '/tests', 0o777, true);
file_put_contents($filterRoot . '/tests/filter.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('matching case', function (): void {
        \Kaly\Tests\expect(1)->toBe(1);
    }),
    \Kaly\Tests\test('other case', function (): void {
        \Kaly\Tests\expect(1)->toBe(1);
    }),
];
PHP);
$filtered = cli(['--filter=matching'], $filterRoot);
checkSame(0, $filtered['exit'], 'CLI --filter exits successfully.');
check(str_contains($filtered['stdout'], 'matching case'), 'CLI --filter keeps the matching test.');
check(!str_contains($filtered['stdout'], 'other case'), 'CLI --filter drops other tests.');
check(preg_match('/^OK  1 test, 1 assertion, .+ \(partial: --filter\)\n\z/m', $filtered['stdout']) === 1, 'The last line names the option that narrowed the run.');
$unfiltered = cli([], $filterRoot);
check(preg_match('/^OK  2 tests, 2 assertions, [0-9.]+ ms\n\z/m', $unfiltered['stdout']) === 1, 'A full run closes with an unqualified verdict.');
$targetedRun = cli(['tests/filter.test.php', '--without=database'], $filterRoot);
check(str_ends_with($targetedRun['stdout'], "(partial: file target, --without)\n"), 'A file target and a tag exclusion are both named.');
$identityRun = cli(['--id=tests/filter.test.php::matching case'], $filterRoot);
check(str_ends_with($identityRun['stdout'], "(partial: --id)\n"), 'An exact identity is named.');
$restrictedIdentity = cli(['--tests=examples/basic', '--id=examples/basic/hello.test.php::VAT is included in the total']);
check(str_ends_with($restrictedIdentity['stdout'], "(partial: --id, --tests)\n"), 'An exact identity does not hide a restricted inventory.');
$restrictedTarget = cli(['--tests=examples/basic', 'examples/basic/hello.test.php']);
check(str_ends_with($restrictedTarget['stdout'], "(partial: file target, --tests)\n"), 'A file target does not hide a restricted inventory.');
$defaultInventoryIdentity = cli(['--tests=tests', '--id=tests/filter.test.php::matching case'], $filterRoot);
check(str_ends_with($defaultInventoryIdentity['stdout'], "(partial: --id)\n"), 'An explicit --tests equal to the configured inventory narrows nothing.');
$restrictedFilter = cli(['--filter=matching', '--tests=tests'], $filterRoot);
checkSame(0, $restrictedFilter['exit'], 'CLI --filter composes with an explicit inventory.');
check(str_contains($restrictedFilter['stdout'], 'matching case'), 'CLI --filter applies inside the explicit inventory.');
check(!str_contains($restrictedFilter['stdout'], 'other case'), 'CLI --filter still drops other tests inside the explicit inventory.');

$required = cli(['plan', '--tests=examples/resources', '--requires=database']);
checkSame(0, $required['exit'], 'CLI --requires exits successfully.');
check(str_contains($required['stdout'], 'Repository returns active users'), 'CLI --requires keeps tagged tests.');
check(!str_contains($required['stdout'], 'Price includes VAT'), 'CLI --requires drops unrelated tests.');

$mergedWithout = cli(['plan', '--tests=examples/resources', '--without=database', '--without=missing']);
checkSame(0, $mergedWithout['exit'], 'Repeated --without exits successfully.');
check(!str_contains($mergedWithout['stdout'], 'Repository returns active users'), 'Repeated --without accumulates tags.');

$mergedRequires = cli(['--tests=examples/resources', '--requires=database', '--requires=missing']);
checkSame(0, $mergedRequires['exit'], 'Repeated --requires exits successfully.');
checkContains('No tests selected (excluded_by_filters)', $mergedRequires['stdout'], 'Repeated --requires accumulates tags.');

$emptyTests = cli(['--tests=']);
checkSame(2, $emptyTests['exit'], 'CLI refuses an empty --tests directory.');
check(str_contains($emptyTests['stderr'], 'non-empty directory'), 'The empty --tests directory is reported.');

$invalidRegex = cli(['--filter=/[/']);
checkSame(2, $invalidRegex['exit'], 'CLI refuses an invalid --filter expression.');
check(str_contains($invalidRegex['stderr'], 'InvalidArgumentException'), 'The CLI reports the exception class.');

$bootstrap = sys_get_temp_dir() . '/kaly-bootstrap-' . bin2hex(random_bytes(6)) . '.php';
$bootstrapMarker = $bootstrap . '.marker';
file_put_contents(
    $bootstrap,
    '<?php file_put_contents(' . var_export($bootstrapMarker, true) . ', "loaded");',
);
$bootstrapped = cli(['plan', '--bootstrap=' . $bootstrap, '--tests=examples/resources']);
checkSame(0, $bootstrapped['exit'], 'CLI accepts a bootstrap file.');
check(is_file($bootstrapMarker), 'CLI loads the bootstrap file before discovery.');

unlink($bootstrapMarker);
$helpWithBootstrap = cli(['--bootstrap=' . $bootstrap, '--help']);
checkSame(0, $helpWithBootstrap['exit'], 'CLI --help exits before loading the bootstrap.');
check(str_contains($helpWithBootstrap['stdout'], 'Usage:'), 'CLI --help prints usage.');
check(!is_file($bootstrapMarker), 'CLI --help does not execute the bootstrap.');
unlink($bootstrap);

if (is_file($bootstrapMarker)) {
    unlink($bootstrapMarker);
}

$missingBootstrapPath = sys_get_temp_dir() . '/missing-kaly-bootstrap-' . bin2hex(random_bytes(6)) . '.php';
$missingBootstrap = cli(['--bootstrap=' . $missingBootstrapPath, '--tests=examples/resources']);
checkSame(2, $missingBootstrap['exit'], 'CLI refuses a missing bootstrap file.');
check(str_contains($missingBootstrap['stderr'], 'bootstrap file not found'), 'The missing bootstrap is reported.');

$missingBootstrapHelp = cli(['--bootstrap=' . $missingBootstrapPath, '--help']);
checkSame(0, $missingBootstrapHelp['exit'], 'CLI --help ignores a missing bootstrap file.');
check(str_contains($missingBootstrapHelp['stdout'], 'Usage:'), 'CLI --help still prints usage with a missing bootstrap.');

$failingBootstrap = sys_get_temp_dir() . '/kaly-bootstrap-throws-' . bin2hex(random_bytes(6)) . '.php';
file_put_contents($failingBootstrap, '<?php throw new RuntimeException("bootstrap boom\u{001B}[31m");');
$failedBootstrap = cli(['--bootstrap=' . $failingBootstrap, '--tests=examples/resources']);
checkSame(2, $failedBootstrap['exit'], 'CLI maps a bootstrap failure to exit 2.');
check(str_contains($failedBootstrap['stderr'], 'bootstrap failed'), 'The bootstrap failure is reported.');
check(str_contains($failedBootstrap['stderr'], 'bootstrap boom\u{001B}[31m'), 'The bootstrap failure message renders control characters visibly.');
check(!str_contains($failedBootstrap['stderr'], "\u{001B}"), 'CLI exception output contains no raw escape character.');

$failedBootstrapHelp = cli(['--bootstrap=' . $failingBootstrap, '--help']);
checkSame(0, $failedBootstrapHelp['exit'], 'CLI --help does not execute a failing bootstrap.');
check(str_contains($failedBootstrapHelp['stdout'], 'Usage:'), 'CLI --help still prints usage with a failing bootstrap.');
unlink($failingBootstrap);

$emptyBootstrap = cli(['--bootstrap=', '--tests=examples/resources']);
checkSame(2, $emptyBootstrap['exit'], 'CLI refuses an empty --bootstrap value.');
check(str_contains($emptyBootstrap['stderr'], 'non-empty path'), 'The empty bootstrap value is reported.');

$missingTests = cli(['--tests=missing-kaly-directory-' . bin2hex(random_bytes(4))]);
checkSame(2, $missingTests['exit'], 'CLI refuses a missing --tests directory.');
check(str_contains($missingTests['stderr'], 'Test directory not found'), 'The missing test directory is reported.');

$missingTestsHelp = cli(['--tests=missing-kaly-directory-' . bin2hex(random_bytes(4)), '--help']);
checkSame(0, $missingTestsHelp['exit'], 'CLI --help ignores a missing test directory.');
check(str_contains($missingTestsHelp['stdout'], 'Usage:'), 'CLI --help still prints usage with a missing test directory.');

$emptyTestsDirectory = sys_get_temp_dir() . '/kaly-empty-tests-' . bin2hex(random_bytes(5));
mkdir($emptyTestsDirectory, 0o777, true);
SmokeState::$fixtures[] = $emptyTestsDirectory;
$emptyJsonPath = sys_get_temp_dir() . '/kaly-empty-report-' . bin2hex(random_bytes(5)) . '.json';
$emptyRun = cli(['--tests=' . $emptyTestsDirectory, '--json=' . $emptyJsonPath]);
checkSame(1, $emptyRun['exit'], 'A full run without any test file exits with 1.');
check(str_contains($emptyRun['stdout'], 'No tests selected (no_tests_found)'), 'The empty inventory is reported.');
$emptyDocument = json_decode((string) file_get_contents($emptyJsonPath), true);
checkSame(false, $emptyDocument['successful'] ?? null, 'An empty inventory is never a successful validation.');
checkSame('no_tests_found', $emptyDocument['emptyReason'] ?? null, 'The empty inventory keeps its explicit reason.');
checkSame(1, count($emptyDocument['runtimeErrors'] ?? []), 'An empty inventory uses the canonical run error in JSON.');
checkSame('<discovery>', $emptyDocument['runtimeErrors'][0]['id'] ?? null, 'The canonical empty-inventory error is shared by run reporters.');
unlink($emptyJsonPath);

$jsonPath = sys_get_temp_dir() . '/kaly-tests-smoke-report-' . bin2hex(random_bytes(6)) . '.json';
$jsonRun = cli(['--tests=examples/resources', '--json=' . $jsonPath]);

if ($jsonRun['exit'] !== 0) {
    fwrite(
        STDERR,
        "CLI full run failed (exit " . $jsonRun['exit'] . ").\n"
        . "--- stdout ---\n" . $jsonRun['stdout'] . "\n"
        . "--- stderr ---\n" . $jsonRun['stderr'] . "\n",
    );
}

checkSame(0, $jsonRun['exit'], 'CLI full run exits successfully.');
check(is_file($jsonPath), 'CLI writes the JSON report.');

$document = json_decode((string) file_get_contents($jsonPath), true);
check(is_array($document), 'The JSON report is valid.');
checkSame(8, $document['totals']['passed'] ?? null, 'The JSON report counts eight passed tests.');
checkSame(8, count($document['tests'] ?? []), 'The JSON report lists every case.');
checkSame(8, $document['totals']['expected'] ?? null, 'The JSON report counts expected cases.');
checkSame(0, $document['totals']['missing'] ?? null, 'The JSON report counts missing cases.');
checkSame([], $document['missing'] ?? null, 'The JSON report lists no missing ids.');
checkSame(null, $document['emptyReason'] ?? null, 'A non-empty JSON report has no empty reason.');
checkSame('full', $document['scope']['selection'] ?? null, 'The JSON report exposes a full selection.');
checkSame(true, $document['scope']['inventoryRestricted'] ?? null, 'The JSON report exposes a custom inventory without a selection file as restricted.');
checkSame(false, $document['scope']['filtered'] ?? null, 'The JSON report exposes no filters.');
checkSame(true, $document['complete'] ?? null, 'The JSON report exposes a complete result.');
checkSame(true, $document['successful'] ?? null, 'The JSON report exposes the consolidated success verdict.');
check(isset($document['phases']['discoveryMs'], $document['phases']['planningMs'], $document['phases']['acquisitionMs']), 'The JSON report exposes phases.');

$temporaryCase = null;

foreach ($document['tests'] ?? [] as $case) {
    if (($case['id'] ?? null) === 'examples/resources/isolation.test.php::Temporary directory receives a file') {
        $temporaryCase = $case;
    }
}

check(is_array($temporaryCase), 'The JSON report contains the temporary-directory case.');
check(
    in_array('Kaly\Tests\Examples\TempDirectory', $temporaryCase['resources'] ?? [], true),
    'The JSON report lists resources acquired before cleanup.',
);
checkSame('closure', $temporaryCase['declarationKind'] ?? null, 'Functional JSON exposes a closure declaration kind.');
check(array_key_exists('class', $temporaryCase) && $temporaryCase['class'] === null, 'Functional JSON exposes no test class.');
check(array_key_exists('method', $temporaryCase) && $temporaryCase['method'] === null, 'Functional JSON exposes no test method.');
checkSame('Temporary directory receives a file', $temporaryCase['name'] ?? null, 'Functional JSON exposes the declaration name.');
unlink($jsonPath);

$reportDirectory = sys_get_temp_dir() . '/kaly-report-dir-' . bin2hex(random_bytes(6));
mkdir($reportDirectory);
$directoryReport = cli(['--tests=examples/basic', '--json=' . $reportDirectory]);
checkSame(2, $directoryReport['exit'], 'CLI refuses a directory as the JSON report path.');
check(str_contains($directoryReport['stderr'], 'directory'), 'The JSON directory error is reported.');
rmdir($reportDirectory);

completeContractHarness('engine');
