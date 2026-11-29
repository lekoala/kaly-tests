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
invalidation:

```sh
composer test:postgres
```

It requires the same environment variables and uses the provider guard: no
default DSN, and a database name must contain `test` unless
`KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1` is set. It is not part of
`composer test`.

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
