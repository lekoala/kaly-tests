<?php

declare(strict_types=1);

/**
 * Opt-in PostgreSQL contract check.
 *
 * Requires an explicit disposable database:
 *
 *   KALY_TEST_POSTGRES_DSN='pgsql:host=127.0.0.1;port=5432;dbname=kaly_tests' \
 *   KALY_TEST_POSTGRES_USER=postgres \
 *   KALY_TEST_POSTGRES_PASSWORD=secret \
 *   composer test:postgres
 *
 * The database name must contain "test" unless
 * KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1 is set. The script truncates its own
 * kaly_users table; never point it at a database whose data matters.
 */

use Kaly\Tests\Definition\DiscoveredTest;
use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Execution\Runner;
use Kaly\Tests\Execution\TestStatus;
use Kaly\Tests\Examples\PostgresConnection;
use Kaly\Tests\Examples\PostgresTransaction;
use Kaly\Tests\Planning\Planner;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\ResourceException;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $dsn = PostgresConnection::resolveDsn();
    PostgresConnection::assertDisposable($dsn);
} catch (ResourceException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");

    exit(2);
}

final class CheckCounter
{
    public static int $count = 0;
}

function check(bool $condition, string $message): void
{
    CheckCounter::$count++;

    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");

        exit(1);
    }
}

function checkStatus(TestStatus $expected, RunResult $result, int $index, string $message): void
{
    $actual = $result->results[$index]->status ?? null;

    check($actual === $expected, $message . ' (got ' . ($actual?->value ?? 'none') . ')');
}

/**
 * @param list<\Kaly\Tests\Definition\TestDefinition> $definitions
 */
function runDefinitions(array $definitions, ResourceDefinitions $resources): RunResult
{
    $tests = [];

    foreach ($definitions as $definition) {
        $tests[] = new DiscoveredTest('postgres/' . $definition->name(), 'tests/postgres.php', $definition);
    }

    $planning = (new Planner($resources))->planAll($tests);
    check($planning->errors === [], 'PostgreSQL scenarios plan without errors.');

    return (new Runner($resources))->run($planning->plans);
}

function secondConnection(string $dsn): PDO
{
    $user = getenv('KALY_TEST_POSTGRES_USER');
    $password = getenv('KALY_TEST_POSTGRES_PASSWORD');

    return new PDO(
        $dsn,
        is_string($user) && $user !== '' ? $user : 'postgres',
        is_string($password) ? $password : '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 1],
    );
}

final class CommittedUsers
{
    private readonly PDO $pdo;

    public function __construct(
        PostgresConnection $connection,
        private readonly string $dsn,
    ) {
        $this->pdo = $connection->pdo();
        $this->reset();
    }

    public function insert(string $name): void
    {
        $this->pdo->prepare('INSERT INTO kaly_users (name) VALUES (?)')->execute([$name]);
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM kaly_users')->fetchColumn();
    }

    public function visibleFromAnotherConnection(string $name): bool
    {
        $statement = secondConnection($this->dsn)->prepare('SELECT COUNT(*) FROM kaly_users WHERE name = ?');
        $statement->execute([$name]);

        return (int) $statement->fetchColumn() === 1;
    }

    public function reset(): void
    {
        $this->pdo->exec('TRUNCATE kaly_users RESTART IDENTITY');
    }

    public function release(): void
    {
        $this->reset();
    }
}

final class ExplodingCleanup
{
    public function release(): void
    {
        throw new ResourceException('Intentional cleanup failure');
    }
}

$transactionalResources = ResourceDefinitions::create()
    ->factory(
        PostgresConnection::class,
        static fn (): PostgresConnection => PostgresConnection::connect($dsn),
        static fn (PostgresConnection $connection) => $connection->close(),
        Scope::Worker,
    )
    ->factory(
        PostgresTransaction::class,
        static fn (PostgresConnection $connection): PostgresTransaction => new PostgresTransaction($connection),
        static fn (PostgresTransaction $transaction) => $transaction->release(),
    )
    ->factory(
        CommittedUsers::class,
        static fn (PostgresConnection $connection): CommittedUsers => new CommittedUsers($connection, $dsn),
        static fn (CommittedUsers $users) => $users->release(),
    );

$result = runDefinitions([
    test('constraint error is contained by the transaction', function (
        PostgresConnection $connection,
        PostgresTransaction $transaction,
    ): void {
        expect($transaction->count())->toBe(0);
        expect(static fn () => $connection->pdo()
            ->prepare('INSERT INTO kaly_users (name) VALUES (NULL)')
            ->execute())
            ->toThrow(PDOException::class);
    }),

    test('a new case starts from the prepared state', function (PostgresTransaction $transaction): void {
        expect($transaction->count())->toBe(0);
    }),

    test('a committed row is visible from a second connection', function (CommittedUsers $users): void {
        $users->insert('committed');

        expect($users->count())->toBe(1);
        expect($users->visibleFromAnotherConnection('committed'))->toBeTrue();
    }),

    test('the committed scenario is reset for the next case', function (CommittedUsers $users): void {
        expect($users->count())->toBe(0);
    }),

    test('rollback does not reset the sequence', function (PostgresConnection $connection): void {
        $pdo = $connection->pdo();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO kaly_users (name) VALUES ('first')");
        $first = (int) $pdo->lastInsertId('kaly_users_id_seq');
        $pdo->rollBack();

        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO kaly_users (name) VALUES ('second')");
        $second = (int) $pdo->lastInsertId('kaly_users_id_seq');
        $pdo->rollBack();

        expect($second > $first)->toBeTrue();
    }),
], $transactionalResources);

check($result->results !== [], 'The transactional scenarios produced results.');
check($result->runtimeErrors === [], 'The transactional worker was released without runtime errors.');
check($result->isSuccessful(), 'The transactional scenarios pass: ' . $result->summaryLine());

$invalidationResources = ResourceDefinitions::create()
    ->factory(
        PostgresConnection::class,
        static fn (): PostgresConnection => PostgresConnection::connect($dsn),
        static fn (PostgresConnection $connection) => $connection->close(),
        Scope::Worker,
    )
    ->factory(
        ExplodingCleanup::class,
        static fn (): ExplodingCleanup => new ExplodingCleanup(),
        static fn (ExplodingCleanup $cleanup) => $cleanup->release(),
    );

$invalidation = runDefinitions([
    test('cleanup failure is reported', function (
        PostgresConnection $connection,
        ExplodingCleanup $cleanup,
    ): void {
        expect($connection->pdo())->toBeInstanceOf(PDO::class);
    }),

    test('the invalidated worker is refused', function (PostgresConnection $connection): void {
        expect($connection->pdo())->toBeInstanceOf(PDO::class);
    }),
], $invalidationResources);

checkStatus(TestStatus::Error, $invalidation, 0, 'The cleanup failure is an error.');
check(
    str_contains($invalidation->results[0]->message, 'Intentional cleanup failure'),
    'The cleanup failure is reported.',
);
checkStatus(TestStatus::Error, $invalidation, 1, 'The next worker consumer is refused.');
check(
    str_contains($invalidation->results[1]->message, 'invalidated'),
    'The refusal explains the worker invalidation.',
);
check(
    in_array(PostgresConnection::class, $invalidation->workerResources, true),
    'The worker resource was acquired before invalidation.',
);

// WorkerContext-based per-run/per-worker PostgreSQL schema isolation
final class IsolatedSchema
{
    public function __construct(
        public readonly PDO $pdo,
        public readonly string $schema,
    ) {}

    public function insert(string $name): void
    {
        $this->pdo->prepare('INSERT INTO kaly_isolated_users (name) VALUES (?)')->execute([$name]);
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM kaly_isolated_users')->fetchColumn();
    }
}

$schemaResources = ResourceDefinitions::create()
    ->factory(
        IsolatedSchema::class,
        static function (WorkerContext $context) use ($dsn): IsolatedSchema {
            $schema = 'kaly_' . $context->run->id . '_w' . $context->id;
            $pdo = secondConnection($dsn);
            $pdo->exec('CREATE SCHEMA ' . $schema);
            $pdo->exec('SET search_path TO ' . $schema);
            $pdo->exec('CREATE TABLE kaly_isolated_users (id SERIAL PRIMARY KEY, name TEXT NOT NULL)');

            return new IsolatedSchema($pdo, $schema);
        },
        static function (IsolatedSchema $isolated): void {
            $isolated->pdo->exec('DROP SCHEMA IF EXISTS ' . $isolated->schema . ' CASCADE');
        },
        Scope::Worker,
    );

$schemaPlan = (new Planner($schemaResources))->planAll([
    new DiscoveredTest(
        'postgres/isolated schema',
        'tests/postgres.php',
        test('writes only inside the worker schema', function (IsolatedSchema $isolated, WorkerContext $context): void {
            $isolated->insert('worker-' . $context->id);
            expect($isolated->count())->toBe(1);
        }),
    ),
]);

$ctxA = new WorkerContext(new RunContext('runa_' . bin2hex(random_bytes(4)), 'postgres', 2), 1, 1001);
$ctxB = new WorkerContext(new RunContext('runb_' . bin2hex(random_bytes(4)), 'postgres', 2), 2, 1002);
$resA = (new Runner($schemaResources, $ctxA))->run($schemaPlan->plans);
$resB = (new Runner($schemaResources, $ctxB))->run($schemaPlan->plans);

check($resA->isSuccessful(), 'WorkerContext schema isolation run A succeeds.');
check($resB->isSuccessful(), 'WorkerContext schema isolation run B succeeds.');

// Real 4-worker parallel run sharing one PostgreSQL database via per-worker schemas
$parallelPgDir = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/kaly-pg-parallel-' . bin2hex(random_bytes(4));
mkdir($parallelPgDir . '/tests', 0o777, true);
file_put_contents($parallelPgDir . '/tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;

final class ParallelWorkerSchema
{
    public function __construct(
        public readonly PDO $pdo,
        public readonly string $schema,
    ) {}
}

$dsn = getenv('KALY_TEST_POSTGRES_DSN');
$user = getenv('KALY_TEST_POSTGRES_USER');
$password = getenv('KALY_TEST_POSTGRES_PASSWORD');

if (!is_string($dsn) || $dsn === '') {
    throw new RuntimeException('KALY_TEST_POSTGRES_DSN is required');
}

return ResourceDefinitions::create()
    ->factory(
        ParallelWorkerSchema::class,
        static function (WorkerContext $context) use ($dsn): ParallelWorkerSchema {
            $schema = 'kaly_' . $context->run->id . '_w' . $context->id;
            $user = getenv('KALY_TEST_POSTGRES_USER');
            $password = getenv('KALY_TEST_POSTGRES_PASSWORD');
            $pdo = new PDO(
                $dsn,
                is_string($user) && $user !== '' ? $user : 'postgres',
                is_string($password) ? $password : '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $pdo->exec('CREATE SCHEMA ' . $schema);
            $pdo->exec('SET search_path TO ' . $schema);
            $pdo->exec('CREATE TABLE worker_items (id SERIAL PRIMARY KEY, label TEXT NOT NULL)');

            return new ParallelWorkerSchema($pdo, $schema);
        },
        static function (ParallelWorkerSchema $db): void {
            $db->pdo->exec('DROP SCHEMA IF EXISTS ' . $db->schema . ' CASCADE');
        },
        Scope::Worker,
    );
PHP);

for ($fileIndex = 1; $fileIndex <= 4; $fileIndex++) {
    file_put_contents($parallelPgDir . '/tests/suite' . $fileIndex . '.test.php', sprintf(<<<'PHP'
<?php
declare(strict_types=1);

use Kaly\Tests\Resource\WorkerContext;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('suite %d writes isolated rows', function (ParallelWorkerSchema $db, WorkerContext $context): void {
        $label = 'suite-%d-worker-' . $context->id;
        $db->pdo->exec('DELETE FROM worker_items');
        $db->pdo->prepare('INSERT INTO worker_items (label) VALUES (?)')->execute([$label]);
        usleep(20_000);
        $rows = $db->pdo->query('SELECT label FROM worker_items')->fetchAll(PDO::FETCH_COLUMN);
        expect($rows)->toBe([$label]);
    }),
];
PHP, $fileIndex, $fileIndex));
}

$pgJson = $parallelPgDir . '/report.json';
$pgStderr = $parallelPgDir . '/stderr.log';
$pgPipes = [];
$pgProc = proc_open(
    [PHP_BINARY, dirname(__DIR__) . '/bin/kaly-tests', '--workers=4', '--no-failed-history', '--json=' . $pgJson],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $pgStderr, 'w']],
    $pgPipes,
    $parallelPgDir,
);
check(is_resource($pgProc), '4-worker PostgreSQL parallel run started.');
fclose($pgPipes[0]);
$pgStdout = (string) stream_get_contents($pgPipes[1]);
fclose($pgPipes[1]);
$pgExit = proc_close($pgProc);
$pgDoc = is_file($pgJson) ? json_decode((string) file_get_contents($pgJson), true) : null;

check($pgExit === 0, '4-worker PostgreSQL parallel run exited 0 (stdout: ' . trim($pgStdout) . ').');
check(is_array($pgDoc) && count($pgDoc['workers'] ?? []) === 4, '4-worker PostgreSQL parallel run used 4 workers.');
$pgRunId = is_array($pgDoc) && is_string($pgDoc['runId'] ?? null) ? $pgDoc['runId'] : '';
check($pgRunId !== '', '4-worker PostgreSQL parallel run recorded runId.');

$verifyPdo = secondConnection($dsn);
$stmt = $verifyPdo->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name LIKE ?');
$stmt->execute(['kaly_' . $pgRunId . '_%']);
$remainingSchemas = (int) $stmt->fetchColumn();
check($remainingSchemas === 0, '4-worker PostgreSQL parallel run dropped all per-worker schemas.');

$cleanupIterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($parallelPgDir, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST,
);

foreach ($cleanupIterator as $cleanupItem) {
    if ($cleanupItem instanceof SplFileInfo) {
        if ($cleanupItem->isDir()) {
            rmdir($cleanupItem->getPathname());
        } else {
            unlink($cleanupItem->getPathname());
        }
    }
}

rmdir($parallelPgDir);

echo 'OK: ' . CheckCounter::$count . " PostgreSQL checks passed.\n";
