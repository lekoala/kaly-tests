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
use App\TempDirectory;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\TestClock;

return ResourceDefinitions::create()
    ->factory(
        TestClock::class,
        static fn (): TestClock => new TestClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
    )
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

`TestClock` is provided by Kaly Tests and uses the suggested `psr/clock`
interface package; `TempDirectory` and `Database` are placeholder application
classes under `src/`. Map `App\` to `src/` in Composer as shown in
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
dependencies are resolved recursively and must be registered too, except for
the runtime-provided `RunContext` and `WorkerContext`. It is never invoked with
the application container as an implicit argument. This is intentionally
different from kaly-di's `Definitions::factory()`: a factory registered there is
invoked with the application container, while a Kaly Tests resource factory
receives the resources declared by its typed parameters.

A release callback receives the released instance as its only argument. It
cannot declare additional dependencies; resolve any auxiliary cleanup through
the resource itself. `tag()` enables the `--without=TAG` and `--requires=TAG`
CLI filters.

A factory must not skip. `skip()` is only interpreted in the test body, so an
environment that is unavailable is an error rather than a skipped suite.

### Named factories for structural composition

The `factory()` parameter is a `Closure`, and a PHP first-class callable *is* a
closure — so a plain method reference works with no API surface added:

```php
return ResourceDefinitions::create()
    ->factory(Database::class, TestResources::database(...))
    ->factory(InvitationRepository::class, TestResources::repository(...))
    ->factory(InvitationService::class, TestResources::service(...));
```

Prefer a named method when the factory is structural: reused across
compositions, expensive enough to navigate and inspect, or meaningful to
external analysis. A first-class callable gives the composition entry a
symbolic identity (navigation, inspection, diff readability, and the
`resourceFactories` provenance in plan JSON keeps its target method), while
the composition file itself stays a thin declaration of the graph. A trivial
factory that only constructs a `TestClock` at its initial instant carries no
such weight: keeping it anonymous next to its registration is clearer, not
inferior. Name what structures, leave anonymous what is local.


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

## Temporal tests

Kaly Tests provides `Kaly\Tests\Resource\TestClock`, a frozen PSR-20 clock whose
time changes only through `set()` and `advance()`. Register it as a Test-scope
resource and expose the same instance through `Psr\Clock\ClockInterface` for the
application. See [Temporal tests](temporal-tests.md).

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

Use a separate disposable database when migrations or database-level objects
require database isolation. Keep this provider in the application and register
it as a Worker resource. The factory can use `WorkerContext` during preparation,
and the release callback drops the database owned by the provider.

- **Name the database for the run and worker.** Derive a suffix from
  `RunContext::$id` and `WorkerContext::$id`. Build a safe SQL identifier from
  an ASCII prefix and the suffix. Shorten only the prefix to fit PostgreSQL's
  default 63-byte identifier limit.
- **Create strictly and track ownership.** Run `CREATE DATABASE` through an
  administrative connection to a different database. A collision must fail
  before the provider records ownership. Drop only the database this provider
  created.
- **Keep connection options.** Change the database name in the application's
  existing connection configuration while preserving credentials and options
  such as `sslmode`, `application_name` and timeouts. For a database URL,
  preserve its other components. For PDO, pass a `pgsql:` DSN to the driver.
  Inject the worker configuration through the composition so it stays scoped
  to that worker.
- **Clean up after preparation failures and release.** After a successful
  creation, drop the database if opening the application connection, migrating,
  or seeding fails. Preserve the preparation error and report any cleanup
  error. Close application connections before the drop, or use
  `DROP DATABASE ... WITH (FORCE)` where supported and appropriate for the
  disposable database.

Create, migrate and seed once per worker. Reset mutable state between cases.
Exercise the provider with concurrent runs, a name collision that leaves the
existing database intact, a failure after creation, a long prefix, and
connection options that survive the database-name change.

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

This example runs from a development checkout:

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
php tests/postgres.php
```

It requires the same environment variables and uses the provider guard: no
default DSN, and a database name must contain `test` unless
`KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1` is set. It is not part of
the default contract suite.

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
        ReportGenerator::class,
        static fn (TestApplication $app): ReportGenerator => $app->get(ReportGenerator::class),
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
  its factory is declared Test. If `FaqSearch` or `ReportGenerator` holds mutable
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

## Timing interpretation

Resource acquisition timings are inclusive of dependency acquisition: when a
resource factory receives another resource, the dependency time is included in
the dependent resource's measured acquisition time as well as in the
dependency's own aggregate. Timings may also overlap across cases or workers.
Use them as diagnostic signals, never as additive exclusive costs or total
wall-clock time.

## Failure semantics

Cleanup runs after success, assertion failure, exception and partial
acquisition. An explicit Test cleanup failure invalidates Worker resources;
later worker-dependent cases fail instead of reusing a potentially compromised
environment. Independent cases may still run. Worker cleanup errors must be
visible and cause a failing run. A resource whose cleanup silently corrupts
state is a provider defect; the engine cannot infer the integrity of arbitrary
resources.

When several releases fail, the container reports every failure in one
`ResourceException`. A failed Worker-scope acquisition invalidates that worker
scope immediately, so later acquisitions are refused with the invalidation reason.
Worker release is nevertheless owned by the runtime or worker session: active
Test resources are cleaned up first, then the Worker resources they depend on
are released. A failed acquisition never closes a Worker dependency from under
a Test resource that is still active.
