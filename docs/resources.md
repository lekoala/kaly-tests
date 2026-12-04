# Resources and isolation

Resources express what a test needs. A resource definition is application-owned
PHP composition. The engine plans dependencies before acquiring them, lazily
creates the requested resources and releases them according to their scope.

## Defining resources

Resources live in `tests/resources.php` by default (or the file passed with
`--resources=FILE`):

```php
<?php

declare(strict_types=1);

use App\Database;
use App\FrozenClock;
use App\TempDirectory;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;

return ResourceDefinitions::create()
    ->factory(FrozenClock::class, static fn (): FrozenClock => new FrozenClock())
    ->factory(
        TempDirectory::class,
        static fn (): TempDirectory => new TempDirectory(),
        static fn (TempDirectory $directory) => $directory->remove(),
    )
    ->factory(
        Database::class,
        static fn (): Database => Database::connect(),
        static fn (Database $database) => $database->close(),
        Scope::Worker,
    )
    ->tag(Database::class, 'database');
```

`FrozenClock`, `TempDirectory` and `Database` are placeholder application
classes under `src/`; map `App\` to `src/` in Composer as shown in
[Getting started](getting-started.md).

The exact signature is:

```php
ResourceDefinitions::create(): self
ResourceDefinitions::factory(
    string $id,
    Closure $factory,
    ?Closure $release = null,
    Scope $scope = Scope::Test,
): self
ResourceDefinitions::tag(string $id, string ...$tags): self
```

The resource id is normally the class name requested by a test parameter. It
may also be an interface, which is the usual way to replace an external
boundary: declare the parameter with the interface type and register the
concrete factory under the interface id.

A factory declares its own dependencies through its typed parameters; those
dependencies are resolved recursively and must be registered too. A release
callback receives the released instance as its only argument. It cannot declare
additional dependencies; resolve any auxiliary cleanup through the resource
itself. `tag()` enables the `--without=TAG` and `--requires=TAG` CLI filters.

A factory must not skip. `skip()` is only interpreted in the test body, so an
environment that is unavailable is an error rather than a skipped suite.

Tags propagate through the resource dependency graph. A test that requires a
resource which itself depends on a tagged resource inherits that tag.

## Two lifetimes

A worker is either the single in-process runner (`--workers=1`), one persistent
child worker process (`--workers=N`), or one `Runtime::invoke()` call.

| Scope | Lifetime | Typical use |
| --- | --- | --- |
| Test (default) | One test case, including one dataset case | Transaction, test clock, recorder, mutable application container |
| Worker | One execution worker (reused across units assigned to that worker) | Prepared database schema, expensive immutable preparation |

A Test resource may depend on a Worker resource; a Worker resource may not
depend on a Test resource. The planner refuses that composition before any
acquisition, and the runtime container enforces the same rule. Worker-scoped
does not mean immutable or automatically safe: the resource author owns state
isolation.

### Run and worker contexts

The runtime automatically provides two readonly context types to resource
factories and tests (in sequential mode, parallel mode and `Runtime::invoke()`):

- `Kaly\Tests\Resource\RunContext`: `string $id`, `string $composition`, `int $workerCount`
- `Kaly\Tests\Resource\WorkerContext`: `RunContext $run`, `int $id`, `int $pid`

Neither type can be registered manually in `ResourceDefinitions`. Use
`$context->run->id` together with `$context->id` to namespace worker-owned
SQLite files, PostgreSQL schemas or temporary directories so parallel workers
and concurrent invocations never collide (for example
`kaly_{$context->run->id}_w{$context->id}`).

A resource is acquired lazily, at the first case that requests it. An ignored or
skipped test acquires nothing. Worker resources are released once after the last
case, in reverse acquisition order. Test resources are released after every
case, also in reverse acquisition order.

## Two kinds of database tests

Keep database policy outside the engine. Prepare the database once within a
worker, then compose one of two Test resources:

- `TransactionalDatabase`: open a transaction for a scenario and roll it back
  during cleanup.
- `CommittedDatabase`: reset disposable state, allow genuine commits and reset
  again at cleanup.

These are illustrative application resource names, not built-in types. A test
may choose its isolation requirements through its signature. A real commit test
should verify visibility through a separate connection where that is the
behavior under test. An outer rollback is not suitable for scenarios that
require a real commit.

PostgreSQL sequences, session state, other connections and some DDL are not
generally reset by an ordinary rollback. A provider must explicitly define its
guarantees. Reset operations must be limited to a dedicated disposable test
database or schema; never run destructive cleanup against an arbitrary DSN.

### Per-worker schema recipe

For parallel runs, the same composition works without changing test bodies. A
Worker resource can create and migrate a schema derived from both contexts:

```php
final class PostgresSchema
{
    private function __construct(
        public readonly PDO $pdo,
        private readonly PDO $admin,
        public readonly string $schema,
    ) {}

    public static function prepare(string $runId, int $workerId): self
    {
        $safeRun = preg_replace('/[^a-z0-9_]/', '', strtolower($runId));
        $dsn = getenv('KALY_TEST_POSTGRES_DSN');

        if (!is_string($safeRun) || $safeRun === '' || !is_string($dsn) || $dsn === '') {
            throw new RuntimeException('KALY_TEST_POSTGRES_DSN and a safe run id are required.');
        }

        $schema = 'kaly_' . $safeRun . '_w' . $workerId;
        $admin = new PDO($dsn);
        $admin->exec('CREATE SCHEMA ' . $schema);

        try {
            $pdo = new PDO($dsn);
            $pdo->exec('SET search_path TO ' . $schema);
            // Run migrations here, once per worker.

            return new self($pdo, $admin, $schema);
        } catch (Throwable $exception) {
            $admin->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');

            throw $exception;
        }
    }

    public function drop(): void
    {
        $this->admin->exec('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
    }
}
```

```php
->factory(
    PostgresSchema::class,
    static fn (WorkerContext $context): PostgresSchema => PostgresSchema::prepare(
        $context->run->id,
        $context->id,
    ),
    static fn (PostgresSchema $schema) => $schema->drop(),
    Scope::Worker,
)
```

Every worker gets `kaly_{$runId}_w{$workerId}`, so two concurrent invocations
never share a schema. The schema and its connection are prepared once per
consuming worker, not once per case. Every connection used by the case, including
a second connection opened for commit visibility, must set the same
`search_path`; the schema name must be a safe identifier, never raw user input.

Schema isolation is a logical test-isolation strategy, not a PostgreSQL security
boundary. A connection can still reference another schema explicitly
(`other_schema.table`), and database-global objects (roles, extensions, some DDL)
are outside it. Use a dedicated disposable database and role for destructive
tests, and keep schema-qualified queries explicit when the behaviour under test
requires them.

### Per-worker database recipe

A schema is the lighter strategy; a separate database is the stronger one when
migrations or database-global objects must be isolated. The engine supplies the
same two contexts; the application owns every SQL statement. Kaly Tests remains
database-agnostic and has no PostgreSQL dependency.

The rules that make the recipe safe:

1. **Derive the name from both contexts.** `RunContext::$id` separates concurrent
   runs; `WorkerContext::$id` separates workers of one run.
2. **Truncate only the prefix.** A PostgreSQL identifier is limited to 63 bytes.
   If the descriptive prefix is long, truncate *it*; never truncate the run or
   worker suffix that carries isolation and ownership.
3. **Create strictly.** `CREATE DATABASE` must fail if the name exists. Reusing a
   database silently would mix two runs. A failure before creation means the
   resource owns nothing and must not drop anything.
4. **Keep the DSN options.** Rebuilding a URL from host/user/database alone drops
   `sslmode`, `application_name`, timeouts and other options. Preserve the query
   string and fragment.
5. **Drop only what you created.** Track ownership after a successful create;
   drop in release and after a partial preparation failure. Use
   `DROP DATABASE ... WITH (FORCE)` when the application may still hold a
   connection.
6. **Inject the URL, do not mutate the environment.** Pass the worker URL to the
   application container (for example a `DatabaseConfig` rebind) so one worker
   cannot change another's composition.

A condensed provider:

```php
final readonly class PostgresDatabase
{
    private function __construct(
        private PDO $pdo,
        private string $adminDsn,
        private string $name,
    ) {}

    public static function prepare(WorkerContext $context, string $dsn): self
    {
        $suffix = sprintf('_r%s_w%d', $context->run->id, $context->id);
        $name = substr(databaseNameOf($dsn), 0, 63 - strlen($suffix)) . $suffix;
        $url = withDatabaseName($dsn, $name); // preserves ?options and #fragment

        $admin = new PDO(adminDsnOf($dsn));
        $admin->exec('CREATE DATABASE "' . $name . '"'); // fails if it exists

        try {
            $pdo = new PDO($url);
            // run migrations and seed once
            return new self($pdo, adminDsnOf($dsn), $name);
        } catch (Throwable $exception) {
            $admin->exec('DROP DATABASE IF EXISTS "' . $name . '" WITH (FORCE)');
            throw $exception;
        }
    }

    public function drop(): void
    {
        $admin = new PDO($this->adminDsn);
        $admin->exec('DROP DATABASE IF EXISTS "' . $this->name . '" WITH (FORCE)');
    }
}
```

```php
->factory(
    PostgresDatabase::class,
    static fn (WorkerContext $context): PostgresDatabase => PostgresDatabase::prepare(
        $context,
        getenv('KALY_TEST_POSTGRES_DSN') ?: throw new RuntimeException('A disposable DSN is required'),
    ),
    static fn (PostgresDatabase $database) => $database->drop(),
    Scope::Worker,
)
```

Test the recipe itself, not only the suite that uses it:

- two real concurrent processes, each preparing and dropping its own database,
  with distinct names and no residual database;
- preparation with an existing name fails and leaves the existing database
  untouched;
- a failure after creation drops the partial database;
- a long descriptive prefix still ends with the exact run/worker suffix;
- a DSN with query options keeps them in the worker URL.

The database is created, migrated and seeded once per worker, then reset between
cases. Two workers of one run and two concurrent runs never share it.

Test-scope resources decide how each case is isolated:

- a transaction resource opens a transaction and rolls it back; fast, but does
  not reset sequences, session settings, other connections or DDL;
- a committed resource allows real commits and resets disposable state in
  cleanup, including sequences where the provider needs that (`TRUNCATE ...
  RESTART IDENTITY`).

The test body only depends on the resource type. Running the same file with
`--workers=1` and `--workers=4` must produce the same case ids, statuses and
assertion totals. Do not make test bodies depend on the worker id or count;
those belong to the composition.

On a hard kill (`SIGKILL`, crash, timeout kill), the engine guarantees process
termination and IPC cleanup, not application cleanup. A crashed worker cannot
drop its schema; a later run must use a different run id or reconcile leftovers
explicitly.

The [`examples/postgres`](../examples/postgres) directory contains a reference
PostgreSQL composition. It needs an explicit disposable database. There is no
default DSN, and the provider refuses a database whose name does not contain
`test` unless `KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1` is set; this guard runs
before any `CREATE` or `TRUNCATE`:

```sh
KALY_TEST_POSTGRES_DSN='pgsql:host=127.0.0.1;port=5432;dbname=kaly_tests' \
KALY_TEST_POSTGRES_USER=postgres \
KALY_TEST_POSTGRES_PASSWORD=secret \
php bin/kaly-tests --tests=examples/postgres
```

The opt-in contract check covers a constraint error, rollback, commit
visibility through a second connection, reset, the sequence caveat and worker
invalidation. It also runs real CLI invocations with four persistent workers,
a bounded synchronization barrier, one schema per run and worker, reuse across
units, transactional and committed isolation, cleanup after an assertion
failure, two concurrent four-worker runs, and an independent check that no
schema remains:

```sh
composer test:postgres
```

It requires the same environment variables and uses the provider guard: no
default DSN, and a database name must contain `test` unless
`KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1` is set. It is not part of
`composer test`.

## Reusing an existing application container

Most applications already have a container: Kaly DI, Symfony DI or any PSR-11
container. Kaly Tests does not replace it. The composition defines the
environment; the application container builds the services.

Boot the application once as a resource, then expose only the services a test
or a probe asks for. `TestApplication` and `TestDatabase` are placeholders for
the application's own bootstrapping:

```php
return ResourceDefinitions::create()
    ->factory(
        TestDatabase::class,
        static fn (): TestDatabase => TestDatabase::create(),
        static function (TestDatabase $database): void {
            $database->drop();
        },
        Scope::Worker,
    )
    ->factory(
        TestApplication::class,
        static fn (TestDatabase $database): TestApplication => TestApplication::boot($database->pdo()),
        static function (TestApplication $app): void {
            $app->shutdown();
        },
        Scope::Worker,
    )
    ->factory(
        FaqSearch::class,
        static fn (TestApplication $app): FaqSearch => $app->get(FaqSearch::class),
    )
    ->factory(
        AgentPipeline::class,
        static fn (TestApplication $app): AgentPipeline => $app->get(AgentPipeline::class),
    );
```

Ownership rules:

- A Worker resource cannot depend on a Test resource; the planner rejects that
  graph. Declare the environment the application needs as Worker too, so the
  database is acquired before the application and released after it.
- Kaly Tests owns the environment: it acquires the application once and
  releases it in reverse acquisition order.
- The application container owns its services. Do not register a release for
  every service resolved from it; release the application once.
- Test scope rebuilds the factory result, not the container's state. A service
  obtained from the long-lived container keeps its state across cases even when
  its factory is declared Test. If `FaqSearch` or `AgentPipeline` holds mutable
  state, reset it explicitly per case, or expose a factory that builds a fresh
  instance instead of returning the container's.
- Rebind the external boundaries in the application before boot (HTTP client,
  clock, database). A service obtained from the container is the exact instance
  the application uses.
- Keep explicit factories for the services you expose. Do not add a generic
  container fallback: an explicit graph is planned and validated before
  acquisition, and an unexpected dependency fails loudly instead of being
  resolved implicitly.

This pattern works with Kaly DI, Symfony DI and any PSR-11 container; there is
no native bridge to maintain.

## Failure semantics

Cleanup runs after success, assertion failure, exception and partial
acquisition. An explicit Test cleanup failure invalidates Worker resources;
later worker-dependent cases fail instead of reusing a potentially compromised
environment. Independent cases may still run. Worker cleanup errors must be
visible and cause a failing run. A resource whose cleanup silently corrupts
state is a provider defect; the engine cannot infer the integrity of arbitrary
resources.

When several releases fail, the container reports every failure in one
`ResourceException`. A failed acquire releases the resources already acquired
and invalidates a worker scope; later acquisitions are refused with the
invalidation reason.
