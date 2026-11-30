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

// ---------------------------------------------------------------------------
// C1: real CLI multiprocess PostgreSQL resource isolation and reuse
// ---------------------------------------------------------------------------

function checkSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n"
            . '  expected: ' . var_export($expected, true) . "\n"
            . '  actual: ' . var_export($actual, true) . "\n");
        exit(1);
    }

    CheckCounter::$count++;
}

function c1Scalar(PDO $pdo, string $sql, array $parameters = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);

    return $statement->fetchColumn();
}

/**
 * @param list<string> $arguments
 * @param array<string, string> $environment
 * @return array{process: resource, stdout: string, stderr: string}
 */
function startKalyCli(string $directory, array $arguments, array $environment): array
{
    $stdout = $directory . '/stdout-' . bin2hex(random_bytes(4)) . '.log';
    $stderr = $directory . '/stderr-' . bin2hex(random_bytes(4)) . '.log';
    $pipes = [];
    $inherited = getenv();

    if (!is_array($inherited)) {
        $inherited = [];
    }

    $process = proc_open(
        array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/kaly-tests'], $arguments),
        [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
        $pipes,
        $directory,
        array_merge($inherited, $environment),
    );

    check(is_resource($process), 'C1 CLI process started.');

    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    return ['process' => $process, 'stdout' => $stdout, 'stderr' => $stderr];
}

/**
 * @param array{process: resource, stdout: string, stderr: string} $handle
 * @return array{exit: int, stdout: string, stderr: string}
 */
function finishKalyCli(array $handle): array
{
    $exit = proc_close($handle['process']);

    return [
        'exit' => $exit,
        'stdout' => is_file($handle['stdout']) ? (string) file_get_contents($handle['stdout']) : '',
        'stderr' => is_file($handle['stderr']) ? (string) file_get_contents($handle['stderr']) : '',
    ];
}

/** @param array{exit: int, stdout: string, stderr: string} $run */
function c1Failure(array $run): string
{
    return 'exit ' . $run['exit'] . "\n--- stdout ---\n" . trim($run['stdout']) . "\n--- stderr ---\n" . trim($run['stderr']);
}

function removeC1Tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }

        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($path);
}

$c1Support = <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\Resource\ResourceException;

final class C1Schema
{
    public function __construct(
        public readonly PDO $pdo,
        public readonly PDO $admin,
        public readonly string $dsn,
        public readonly string $prefix,
        public readonly string $runId,
        public readonly int $workerId,
        public readonly string $schema,
    ) {}

    public function secondConnection(): PDO
    {
        $user = getenv('KALY_TEST_POSTGRES_USER');
        $password = getenv('KALY_TEST_POSTGRES_PASSWORD');
        $pdo = new PDO(
            $this->dsn,
            is_string($user) && $user !== '' ? $user : 'postgres',
            is_string($password) ? $password : '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2],
        );
        $pdo->exec('SET search_path TO ' . $this->schema);

        return $pdo;
    }

    public function count(string $table): int
    {
        if (!in_array($table, ['c1_items', 'c1_worker_items'], true)) {
            throw new ResourceException('Unknown C1 table: ' . $table);
        }

        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    /** @return list<string> */
    public function labels(): array
    {
        return $this->pdo->query('SELECT label FROM c1_worker_items ORDER BY label')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function logCleanup(string $resource): void
    {
        $this->admin->prepare(
            'INSERT INTO kaly_c1_cleanups (prefix, run_id, worker_id, resource) VALUES (?, ?, ?, ?)',
        )->execute([$this->prefix, $this->runId, $this->workerId, $resource]);
    }
}

final class C1Transactional
{
    public function __construct(private readonly C1Schema $schema)
    {
        if (!$schema->pdo->beginTransaction()) {
            throw new ResourceException('Cannot begin C1 transaction.');
        }
    }

    public function insert(string $label): void
    {
        $this->schema->pdo->prepare('INSERT INTO c1_items (label) VALUES (?)')->execute([$label]);
    }

    public function insertNull(): void
    {
        $this->schema->pdo->prepare('INSERT INTO c1_items (label) VALUES (NULL)')->execute();
    }

    public function insertReturningId(string $label): int
    {
        $this->insert($label);

        return (int) $this->schema->pdo->lastInsertId('c1_items_id_seq');
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_map(
            static fn (mixed $id): int => (int) $id,
            $this->schema->pdo->query('SELECT id FROM c1_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
        );
    }

    public function count(): int
    {
        return $this->schema->count('c1_items');
    }

    public function release(): void
    {
        if ($this->schema->pdo->inTransaction()) {
            $this->schema->pdo->rollBack();
        }

        $this->schema->logCleanup('transactional');
    }
}

final class C1Committed
{
    public function __construct(private readonly C1Schema $schema)
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->schema->pdo->exec('TRUNCATE c1_items RESTART IDENTITY');
    }

    public function commit(string $label): int
    {
        $this->schema->pdo->beginTransaction();
        $this->schema->pdo->prepare('INSERT INTO c1_items (label) VALUES (?)')->execute([$label]);
        $id = (int) $this->schema->pdo->lastInsertId('c1_items_id_seq');
        $this->schema->pdo->commit();

        return $id;
    }

    public function count(): int
    {
        return $this->schema->count('c1_items');
    }

    public function visibleFromSecondConnection(string $label): bool
    {
        $statement = $this->schema->secondConnection()->prepare('SELECT COUNT(*) FROM c1_items WHERE label = ?');
        $statement->execute([$label]);

        return (int) $statement->fetchColumn() === 1;
    }

    public function release(): void
    {
        $this->reset();
        $this->schema->logCleanup('committed');
    }
}
PHP;

$c1Resources = <<<'PHP'
<?php

declare(strict_types=1);

require_once __DIR__ . '/Support.php';

use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\ResourceException;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;

$dsn = getenv('KALY_TEST_POSTGRES_DSN');
$prefix = getenv('KALY_TEST_C1_PREFIX');
$expected = getenv('KALY_TEST_C1_BARRIER');

if (!is_string($dsn) || $dsn === '') {
    throw new RuntimeException('KALY_TEST_POSTGRES_DSN is required');
}

if (!is_string($prefix) || preg_match('/^[a-z0-9_]{1,24}$/', $prefix) !== 1) {
    throw new RuntimeException('KALY_TEST_C1_PREFIX is required and must be a safe identifier');
}

$expected = is_string($expected) && $expected !== '' ? (int) $expected : 4;

$connect = static function () use ($dsn): PDO {
    $user = getenv('KALY_TEST_POSTGRES_USER');
    $password = getenv('KALY_TEST_POSTGRES_PASSWORD');

    return new PDO(
        $dsn,
        is_string($user) && $user !== '' ? $user : 'postgres',
        is_string($password) ? $password : '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2],
    );
};

return ResourceDefinitions::create()
    ->factory(
        C1Schema::class,
        static function (WorkerContext $context) use ($connect, $dsn, $prefix, $expected): C1Schema {
            $admin = $connect();
            $runId = preg_replace('/[^a-z0-9_]/', '', strtolower($context->run->id));

            if (!is_string($runId) || $runId === '') {
                throw new ResourceException('Invalid run id for a C1 schema');
            }

            $schema = $prefix . '_' . $runId . '_w' . $context->id;
            $admin->exec('CREATE SCHEMA ' . $schema);
            $admin->prepare(
                'INSERT INTO kaly_c1_barrier (prefix, run_id, worker_id, schema_name, pid) VALUES (?, ?, ?, ?, ?)',
            )->execute([$prefix, $context->run->id, $context->id, $schema, $context->pid]);

            $deadline = microtime(true) + 20.0;
            $arrived = 0;

            do {
                $statement = $admin->prepare('SELECT COUNT(*) FROM kaly_c1_barrier WHERE prefix = ?');
                $statement->execute([$prefix]);
                $arrived = (int) $statement->fetchColumn();

                if ($arrived >= $expected) {
                    break;
                }

                usleep(20_000);
            } while (microtime(true) < $deadline);

            if ($arrived < $expected) {
                throw new ResourceException(sprintf(
                    'C1 barrier timed out: %d of %d workers arrived for prefix %s.',
                    $arrived,
                    $expected,
                    $prefix,
                ));
            }

            if (getenv('KALY_TEST_C1_RELEASE') === '1') {
                do {
                    $statement = $admin->prepare('SELECT COUNT(*) FROM kaly_c1_release WHERE prefix = ?');
                    $statement->execute([$prefix]);

                    if ((int) $statement->fetchColumn() > 0) {
                        break;
                    }

                    usleep(20_000);
                } while (microtime(true) < $deadline);
            }

            $pdo = $connect();
            $pdo->exec('SET search_path TO ' . $schema);
            $pdo->exec('CREATE TABLE c1_items (id SERIAL PRIMARY KEY, label TEXT NOT NULL)');
            $pdo->exec('CREATE TABLE c1_worker_items (id SERIAL PRIMARY KEY, label TEXT NOT NULL)');
            $pdo->prepare('INSERT INTO c1_worker_items (label) VALUES (?)')->execute(['worker-' . $context->id]);
            $admin->prepare(
                'INSERT INTO kaly_c1_migrations (prefix, run_id, worker_id, schema_name, pid) VALUES (?, ?, ?, ?, ?)',
            )->execute([$prefix, $context->run->id, $context->id, $schema, $context->pid]);

            return new C1Schema($pdo, $admin, $dsn, $prefix, $context->run->id, $context->id, $schema);
        },
        static function (C1Schema $schema): void {
            $labels = $schema->pdo->query('SELECT label FROM c1_worker_items ORDER BY label')->fetchAll(PDO::FETCH_COLUMN);
            $itemRows = (int) $schema->pdo->query('SELECT COUNT(*) FROM c1_items')->fetchColumn();
            $schema->admin->prepare(
                'INSERT INTO kaly_c1_snapshots (prefix, run_id, worker_id, schema_name, labels, item_rows) VALUES (?, ?, ?, ?, ?, ?)',
            )->execute([
                $schema->prefix,
                $schema->runId,
                $schema->workerId,
                $schema->schema,
                (string) json_encode($labels),
                $itemRows,
            ]);
            $schema->admin->prepare(
                'INSERT INTO kaly_c1_drops (prefix, run_id, worker_id, schema_name) VALUES (?, ?, ?, ?)',
            )->execute([$schema->prefix, $schema->runId, $schema->workerId, $schema->schema]);
            $schema->admin->exec('DROP SCHEMA IF EXISTS ' . $schema->schema . ' CASCADE');
        },
        Scope::Worker,
    )
    ->factory(
        C1Transactional::class,
        static fn (C1Schema $schema): C1Transactional => new C1Transactional($schema),
        static fn (C1Transactional $resource): mixed => $resource->release(),
    )
    ->factory(
        C1Committed::class,
        static fn (C1Schema $schema): C1Committed => new C1Committed($schema),
        static fn (C1Committed $resource): mixed => $resource->release(),
    );
PHP;

$c1Transactional = <<<'PHP'
<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('transactional 01 starts empty', function (C1Transactional $tx): void {
        expect($tx->count())->toBe(0);
        $tx->insert('tx-01');
        expect($tx->count())->toBe(1);
    }),
    test('transactional 02 starts empty again', function (C1Transactional $tx): void {
        expect($tx->count())->toBe(0);
        $tx->insert('tx-02');
        expect($tx->count())->toBe(1);
    }),
    test('transactional 03 contains a constraint error', function (C1Transactional $tx): void {
        expect(static fn () => $tx->insertNull())->toThrow(PDOException::class);
    }),
    test('transactional 04 keeps its own rows', function (C1Transactional $tx): void {
        $tx->insert('tx-04-a');
        $tx->insert('tx-04-b');
        $ids = $tx->ids();
        expect(count($ids))->toBe(2);
        expect($ids[1] > $ids[0])->toBeTrue();
    }),
    test('transactional 05 starts from the prepared state', function (C1Transactional $tx): void {
        expect($tx->count())->toBe(0);
    }),
    test('transactional 06 contains another error', function (C1Transactional $tx): void {
        expect(static fn () => $tx->insertNull())->toThrow(PDOException::class);
    }),
    test('transactional 07 rolls back its rows', function (C1Transactional $tx): void {
        $tx->insert('tx-07');
        expect($tx->count())->toBe(1);
    }),
    test('transactional 08 does not reset the sequence', function (C1Transactional $tx): void {
        $first = $tx->insertReturningId('tx-08-a');
        $second = $tx->insertReturningId('tx-08-b');
        expect($second > $first)->toBeTrue();
    }),
];
PHP;

$c1Committed = <<<'PHP'
<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('committed 01 commits and is visible elsewhere', function (C1Committed $db): void {
        expect($db->count())->toBe(0);
        $db->commit('c-01');
        expect($db->count())->toBe(1);
        expect($db->visibleFromSecondConnection('c-01'))->toBeTrue();
    }),
    test('committed 02 is reset after the previous case', function (C1Committed $db): void {
        expect($db->count())->toBe(0);
    }),
    test('committed 03 resets the sequence', function (C1Committed $db): void {
        expect($db->commit('c-03'))->toBe(1);
    }),
    test('committed 04 commits another row', function (C1Committed $db): void {
        expect($db->count())->toBe(0);
        $db->commit('c-04');
        expect($db->visibleFromSecondConnection('c-04'))->toBeTrue();
    }),
    test('committed 05 is reset again', function (C1Committed $db): void {
        expect($db->count())->toBe(0);
    }),
    test('committed 06 commits two rows', function (C1Committed $db): void {
        $db->commit('c-06-a');
        $db->commit('c-06-b');
        expect($db->count())->toBe(2);
    }),
    test('committed 07 sees no residue', function (C1Committed $db): void {
        expect($db->count())->toBe(0);
    }),
    test('committed 08 sees no residue either', function (C1Committed $db): void {
        expect($db->count())->toBe(0);
    }),
];
PHP;

$c1WorkerCases = '';

for ($c1Index = 1; $c1Index <= 16; $c1Index++) {
    $c1WorkerCases .= sprintf(<<<'PHP'
    test('worker case %02d uses its own schema', function (C1Schema $schema, WorkerContext $context): void {
        expect($schema->workerId)->toBe($context->id);
        expect(str_ends_with($schema->schema, '_w' . $context->id))->toBeTrue();
        expect($schema->count('c1_worker_items'))->toBe(1);
        expect($schema->labels())->toBe(['worker-' . $context->id]);
    }),

PHP, $c1Index);
}

$c1Worker = "<?php\n\ndeclare(strict_types=1);\n\nuse Kaly\\Tests\\Resource\\WorkerContext;\n\nuse function Kaly\\Tests\\expect;\nuse function Kaly\\Tests\\test;\n\nreturn [\n" . $c1WorkerCases . "];\n";

$c1Failing = <<<'PHP'
<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('committed failure still resets its schema', function (C1Committed $db): void {
        $db->commit('failure-marker');
        expect($db->count())->toBe(1);
        expect(1)->toBe(2);
    }),
];
PHP;

$c1Base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
$c1Main = $c1Base . '/kaly-c1-main-' . bin2hex(random_bytes(5));
$c1FailDir = $c1Base . '/kaly-c1-fail-' . bin2hex(random_bytes(5));
$c1Directories = [$c1Main, $c1FailDir];

foreach ([$c1Main . '/tests', $c1FailDir . '/tests'] as $c1TestsDir) {
    check(mkdir($c1TestsDir, 0o777, true) || is_dir($c1TestsDir), 'C1 fixture directory created: ' . $c1TestsDir);
}

foreach ([[$c1Main, $c1Support, $c1Resources], [$c1FailDir, $c1Support, $c1Resources]] as [$c1Directory, $c1SupportCode, $c1ResourcesCode]) {
    check(file_put_contents($c1Directory . '/tests/Support.php', $c1SupportCode) !== false, 'C1 support fixture written.');
    check(file_put_contents($c1Directory . '/tests/resources.php', $c1ResourcesCode) !== false, 'C1 resources fixture written.');
}

check(file_put_contents($c1Main . '/tests/transactional.test.php', $c1Transactional) !== false, 'C1 transactional fixture written.');
check(file_put_contents($c1Main . '/tests/committed.test.php', $c1Committed) !== false, 'C1 committed fixture written.');
check(file_put_contents($c1Main . '/tests/worker.test.php', $c1Worker) !== false, 'C1 worker fixture written.');
check(file_put_contents($c1FailDir . '/tests/failing.test.php', $c1Failing) !== false, 'C1 failing fixture written.');

$c1PrefixSingle = 'kc_' . bin2hex(random_bytes(4));
$c1PrefixConcurrent = 'kc_' . bin2hex(random_bytes(4));
$c1PrefixFailing = 'kc_' . bin2hex(random_bytes(4));
$c1Pdo = secondConnection($dsn);

foreach (['kaly_c1_cleanups', 'kaly_c1_snapshots', 'kaly_c1_drops', 'kaly_c1_migrations', 'kaly_c1_barrier', 'kaly_c1_release'] as $c1Table) {
    $c1Pdo->exec('DROP TABLE IF EXISTS ' . $c1Table);
}

$c1Pdo->exec('CREATE TABLE kaly_c1_barrier (
    prefix TEXT NOT NULL,
    run_id TEXT NOT NULL,
    worker_id INT NOT NULL,
    schema_name TEXT NOT NULL,
    pid INT NOT NULL,
    arrived_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (prefix, run_id, worker_id)
)');
$c1Pdo->exec('CREATE TABLE kaly_c1_migrations (
    prefix TEXT NOT NULL,
    run_id TEXT NOT NULL,
    worker_id INT NOT NULL,
    schema_name TEXT NOT NULL,
    pid INT NOT NULL,
    migrated_at TIMESTAMPTZ NOT NULL DEFAULT now()
)');
$c1Pdo->exec('CREATE TABLE kaly_c1_drops (
    prefix TEXT NOT NULL,
    run_id TEXT NOT NULL,
    worker_id INT NOT NULL,
    schema_name TEXT NOT NULL,
    dropped_at TIMESTAMPTZ NOT NULL DEFAULT now()
)');
$c1Pdo->exec('CREATE TABLE kaly_c1_cleanups (
    prefix TEXT NOT NULL,
    run_id TEXT NOT NULL,
    worker_id INT NOT NULL,
    resource TEXT NOT NULL,
    cleaned_at TIMESTAMPTZ NOT NULL DEFAULT now()
)');
$c1Pdo->exec('CREATE TABLE kaly_c1_release (
    prefix TEXT PRIMARY KEY,
    released_at TIMESTAMPTZ NOT NULL DEFAULT now()
)');
$c1Pdo->exec('CREATE TABLE kaly_c1_snapshots (
    prefix TEXT NOT NULL,
    run_id TEXT NOT NULL,
    worker_id INT NOT NULL,
    schema_name TEXT NOT NULL,
    labels TEXT NOT NULL,
    item_rows INT NOT NULL,
    snapped_at TIMESTAMPTZ NOT NULL DEFAULT now()
)');

$c1DropSchemas = static function (PDO $pdo, string $prefix): int {
    $statement = $pdo->prepare(
        'SELECT schema_name FROM information_schema.schemata WHERE starts_with(schema_name::text, ?)',
    );
    $statement->execute([$prefix]);
    $count = 0;

    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $schemaName) {
        if (is_string($schemaName) && preg_match('/^[a-z0-9_]+$/', $schemaName) === 1) {
            $pdo->exec('DROP SCHEMA IF EXISTS ' . $schemaName . ' CASCADE');
            $count++;
        }
    }

    return $count;
};

register_shutdown_function(static function () use ($c1Directories, $c1DropSchemas, $c1PrefixSingle, $c1PrefixConcurrent, $c1PrefixFailing, $dsn): void {
    try {
        $pdo = secondConnection($dsn);

        foreach ([$c1PrefixSingle, $c1PrefixConcurrent, $c1PrefixFailing] as $prefix) {
            $c1DropSchemas($pdo, $prefix);
        }

        foreach (['kaly_c1_cleanups', 'kaly_c1_snapshots', 'kaly_c1_drops', 'kaly_c1_migrations', 'kaly_c1_barrier', 'kaly_c1_release'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    } catch (Throwable) {
        // Shutdown cleanup is best effort; the explicit checks already ran.
    }

    foreach ($c1Directories as $directory) {
        removeC1Tree($directory);
    }
});

$c1Report = $c1Main . '/report.json';
$c1Junit = $c1Main . '/report.xml';
$c1Run = finishKalyCli(startKalyCli(
    $c1Main,
    ['--tests=tests', '--workers=4', '--no-failed-history', '--json=' . $c1Report, '--junit=' . $c1Junit],
    ['KALY_TEST_C1_PREFIX' => $c1PrefixSingle, 'KALY_TEST_C1_BARRIER' => '4'],
));

checkSame(0, $c1Run['exit'], 'C1 four-worker PostgreSQL run exits 0. ' . c1Failure($c1Run));
check(is_file($c1Report), 'C1 four-worker run writes its JSON report.');
$c1Doc = json_decode((string) file_get_contents($c1Report), true);
check(is_array($c1Doc), 'C1 four-worker JSON report is valid.');
checkSame(4, $c1Doc['workerCount'] ?? null, 'C1 four-worker run reports workerCount=4.');
checkSame(4, count($c1Doc['workers'] ?? []), 'C1 four-worker run includes four worker summaries.');
checkSame(32, $c1Doc['totals']['passed'] ?? null, 'C1 four-worker run passes all 32 cases.');
checkSame(32, $c1Doc['totals']['expected'] ?? null, 'C1 four-worker run accounts for all 32 cases.');
checkSame('worker', $c1Doc['resourceStats']['C1Schema']['scope'] ?? null, 'C1Schema is a worker resource.');
checkSame(4, $c1Doc['resourceStats']['C1Schema']['acquisitions'] ?? null, 'C1Schema is acquired once per worker.');

$c1SingleRunId = is_string($c1Doc['runId'] ?? null) ? $c1Doc['runId'] : '';
check($c1SingleRunId !== '', 'C1 four-worker run records a run id.');

$c1CaseCounts = [];
$c1CasesByWorker = [];

foreach ($c1Doc['workers'] as $c1WorkerSummary) {
    $c1CaseCounts[] = (int) ($c1WorkerSummary['cases'] ?? 0);
    $c1CasesByWorker[(int) $c1WorkerSummary['id']] = (int) ($c1WorkerSummary['cases'] ?? 0);
}

checkSame(32, array_sum($c1CaseCounts), 'C1 worker summaries account for every case.');
check(min($c1CaseCounts) > 0, 'C1 every worker executed at least one case.');
check(max($c1CaseCounts) > 4, 'C1 at least one worker reused its resource across several units.');

checkSame(4, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM kaly_c1_barrier WHERE prefix = ?', [$c1PrefixSingle]), 'C1 four workers reached the synchronization barrier.');
checkSame(1, (int) c1Scalar($c1Pdo, 'SELECT COUNT(DISTINCT run_id) FROM kaly_c1_barrier WHERE prefix = ?', [$c1PrefixSingle]), 'C1 barrier rows belong to one run.');
checkSame(4, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM kaly_c1_migrations WHERE prefix = ?', [$c1PrefixSingle]), 'C1 schema preparation ran once per worker, not once per test.');
checkSame(4, (int) c1Scalar($c1Pdo, 'SELECT COUNT(DISTINCT schema_name) FROM kaly_c1_migrations WHERE prefix = ?', [$c1PrefixSingle]), 'C1 each worker migrated a distinct schema.');
checkSame(4, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM kaly_c1_drops WHERE prefix = ?', [$c1PrefixSingle]), 'C1 each worker released its schema exactly once.');
checkSame(8, (int) c1Scalar($c1Pdo, "SELECT COUNT(*) FROM kaly_c1_cleanups WHERE prefix = ? AND resource = 'transactional'", [$c1PrefixSingle]), 'C1 every transactional case rolled back.');
checkSame(8, (int) c1Scalar($c1Pdo, "SELECT COUNT(*) FROM kaly_c1_cleanups WHERE prefix = ? AND resource = 'committed'", [$c1PrefixSingle]), 'C1 every committed case reset its schema.');

$c1SnapshotRows = $c1Pdo->prepare('SELECT worker_id, labels, item_rows FROM kaly_c1_snapshots WHERE prefix = ? ORDER BY worker_id');
$c1SnapshotRows->execute([$c1PrefixSingle]);
$c1Snapshots = [];

foreach ($c1SnapshotRows->fetchAll(PDO::FETCH_ASSOC) as $c1Snapshot) {
    $c1Snapshots[(int) $c1Snapshot['worker_id']] = [
        'labels' => json_decode((string) $c1Snapshot['labels'], true),
        'itemRows' => (int) $c1Snapshot['item_rows'],
    ];
}

checkSame(4, count($c1Snapshots), 'C1 each worker recorded a snapshot before releasing its schema.');

$c1MigrationRows = $c1Pdo->prepare('SELECT worker_id, schema_name FROM kaly_c1_migrations WHERE prefix = ? ORDER BY worker_id');
$c1MigrationRows->execute([$c1PrefixSingle]);
$c1Schemas = [];

foreach ($c1MigrationRows->fetchAll(PDO::FETCH_ASSOC) as $c1Row) {
    $c1SchemaName = (string) $c1Row['schema_name'];
    $c1Schemas[] = $c1SchemaName;
    check(preg_match('/^[a-z0-9_]+$/', $c1SchemaName) === 1, 'C1 schema name is a safe identifier.');
    check(str_contains($c1SchemaName, '_' . $c1SingleRunId . '_w' . (int) $c1Row['worker_id']), 'C1 schema name includes the run id and worker id.');

    $c1Snapshot = $c1Snapshots[(int) $c1Row['worker_id']] ?? null;
    check(is_array($c1Snapshot), 'C1 worker ' . (int) $c1Row['worker_id'] . ' wrote a snapshot.');
    checkSame(['worker-' . (int) $c1Row['worker_id']], $c1Snapshot['labels'] ?? null, 'C1 worker ' . (int) $c1Row['worker_id'] . ' cannot see another worker row.');
    checkSame(0, $c1Snapshot['itemRows'] ?? null, 'C1 schema ' . $c1SchemaName . ' has no residual test data.');
}

checkSame(4, count(array_unique($c1Schemas)), 'C1 four distinct schemas served the run.');
checkSame(0, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM information_schema.schemata WHERE starts_with(schema_name::text, ?)', [$c1PrefixSingle]), 'C1 no schema remains after the four-worker run.');

$c1Xml = simplexml_load_file($c1Junit);
check($c1Xml instanceof SimpleXMLElement, 'C1 four-worker JUnit report is valid XML.');
checkSame('32', (string) $c1Xml['tests'], 'C1 JUnit report counts all 32 cases.');

// Two concurrent four-worker runs must use eight distinct schemas and leave none behind.
$c1ReportA = $c1Main . '/concurrent-a.json';
$c1ReportB = $c1Main . '/concurrent-b.json';
$c1EnvConcurrent = [
    'KALY_TEST_C1_PREFIX' => $c1PrefixConcurrent,
    'KALY_TEST_C1_BARRIER' => '8',
    'KALY_TEST_C1_RELEASE' => '1',
];
$c1RunA = startKalyCli($c1Main, ['--tests=tests', '--workers=4', '--no-failed-history', '--json=' . $c1ReportA], $c1EnvConcurrent);
$c1RunB = startKalyCli($c1Main, ['--tests=tests', '--workers=4', '--no-failed-history', '--json=' . $c1ReportB], $c1EnvConcurrent);

$c1Observed = [];
$c1Deadline = microtime(true) + 20.0;

do {
    $c1Statement = $c1Pdo->prepare('SELECT schema_name FROM information_schema.schemata WHERE starts_with(schema_name::text, ?)');
    $c1Statement->execute([$c1PrefixConcurrent]);
    $c1Observed = $c1Statement->fetchAll(PDO::FETCH_COLUMN);

    if (count($c1Observed) >= 8) {
        break;
    }

    usleep(20_000);
} while (microtime(true) < $c1Deadline);

// Release the barrier even when the observation failed, so both runs finish
// and the failed check reports the real state instead of a 20s timeout.
$c1Pdo->prepare('INSERT INTO kaly_c1_release (prefix) VALUES (?) ON CONFLICT DO NOTHING')
    ->execute([$c1PrefixConcurrent]);

$c1CompletedA = finishKalyCli($c1RunA);
$c1CompletedB = finishKalyCli($c1RunB);

checkSame(0, $c1CompletedA['exit'], 'C1 concurrent run A exits 0. ' . c1Failure($c1CompletedA));
checkSame(0, $c1CompletedB['exit'], 'C1 concurrent run B exits 0. ' . c1Failure($c1CompletedB));
checkSame(8, count($c1Observed), 'C1 two concurrent runs expose eight schemas at the barrier.');
checkSame(8, (int) c1Scalar($c1Pdo, 'SELECT COUNT(DISTINCT schema_name) FROM kaly_c1_migrations WHERE prefix = ?', [$c1PrefixConcurrent]), 'C1 two concurrent runs migrated eight distinct schemas.');

$c1DocA = is_file($c1ReportA) ? json_decode((string) file_get_contents($c1ReportA), true) : null;
$c1DocB = is_file($c1ReportB) ? json_decode((string) file_get_contents($c1ReportB), true) : null;
check(is_array($c1DocA), 'C1 concurrent run A writes a JSON report.');
check(is_array($c1DocB), 'C1 concurrent run B writes a JSON report.');
$c1RunIdA = is_array($c1DocA) && is_string($c1DocA['runId'] ?? null) ? $c1DocA['runId'] : '';
$c1RunIdB = is_array($c1DocB) && is_string($c1DocB['runId'] ?? null) ? $c1DocB['runId'] : '';
check($c1RunIdA !== '' && $c1RunIdB !== '' && $c1RunIdA !== $c1RunIdB, 'C1 concurrent runs use distinct run ids.');
checkSame(32, $c1DocA['totals']['passed'] ?? null, 'C1 concurrent run A passes all cases.');
checkSame(32, $c1DocB['totals']['passed'] ?? null, 'C1 concurrent run B passes all cases.');

foreach ([$c1RunIdA, $c1RunIdB] as $c1RunId) {
    $c1Owned = array_values(array_filter(
        $c1Observed,
        static fn (mixed $schema): bool => is_string($schema) && str_contains($schema, $c1RunId),
    ));
    checkSame(4, count($c1Owned), 'C1 each concurrent run owns four schemas.');
}

checkSame(8, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM kaly_c1_barrier WHERE prefix = ?', [$c1PrefixConcurrent]), 'C1 eight workers reached the concurrent barrier.');
checkSame(8, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM kaly_c1_migrations WHERE prefix = ?', [$c1PrefixConcurrent]), 'C1 concurrent runs migrated eight schemas in total.');
checkSame(8, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM kaly_c1_drops WHERE prefix = ?', [$c1PrefixConcurrent]), 'C1 concurrent runs released eight schemas in total.');
checkSame(0, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM information_schema.schemata WHERE starts_with(schema_name::text, ?)', [$c1PrefixConcurrent]), 'C1 no schema remains after both concurrent runs.');

// A failed assertion must still release the test resource and drop the schema.
$c1FailReport = $c1FailDir . '/report.json';
$c1FailRun = finishKalyCli(startKalyCli(
    $c1FailDir,
    ['--tests=tests', '--workers=2', '--no-failed-history', '--json=' . $c1FailReport],
    ['KALY_TEST_C1_PREFIX' => $c1PrefixFailing, 'KALY_TEST_C1_BARRIER' => '1'],
));

checkSame(1, $c1FailRun['exit'], 'C1 failing run exits 1. ' . c1Failure($c1FailRun));
$c1FailDoc = is_file($c1FailReport) ? json_decode((string) file_get_contents($c1FailReport), true) : null;
check(is_array($c1FailDoc), 'C1 failing run writes a JSON report.');
checkSame(1, $c1FailDoc['totals']['failed'] ?? null, 'C1 failing run reports one failed case.');
$c1FailRunId = is_string($c1FailDoc['runId'] ?? null) ? $c1FailDoc['runId'] : '';
checkSame(1, (int) c1Scalar($c1Pdo, "SELECT COUNT(*) FROM kaly_c1_cleanups WHERE prefix = ? AND run_id = ? AND resource = 'committed'", [$c1PrefixFailing, $c1FailRunId]), 'C1 committed cleanup ran after the assertion failure.');
checkSame(1, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM kaly_c1_drops WHERE prefix = ?', [$c1PrefixFailing]), 'C1 failing run released its schema.');
checkSame(0, (int) c1Scalar($c1Pdo, 'SELECT COUNT(*) FROM information_schema.schemata WHERE starts_with(schema_name::text, ?)', [$c1PrefixFailing]), 'C1 no schema remains after the failing run.');

foreach (['kaly_c1_cleanups', 'kaly_c1_snapshots', 'kaly_c1_drops', 'kaly_c1_migrations', 'kaly_c1_barrier', 'kaly_c1_release'] as $c1Table) {
    $c1Pdo->exec('DROP TABLE IF EXISTS ' . $c1Table);
}

foreach ($c1Directories as $c1Directory) {
    removeC1Tree($c1Directory);
}

echo 'OK: ' . CheckCounter::$count . " PostgreSQL checks passed.\n";
