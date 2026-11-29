# Tests

The default suite is the independent contract harness. It does not use the
runner to judge the runner's own behavior: `tests/contracts/engine.php` and
`tests/contracts/selection.php` are standalone PHP scripts with their own
checks, and `tests/run.php` executes both in separate processes.

```sh
composer test
composer test:no-assertions
```

`tests/run.php` forwards the current `zend.assertions` value explicitly to each
child process, so `composer test:no-assertions` really runs both harnesses with
assertions disabled.

## PostgreSQL

`tests/postgres.php` is opt-in and needs an explicit disposable database:

```sh
KALY_TEST_POSTGRES_DSN='pgsql:host=127.0.0.1;port=5432;dbname=kaly_tests' \
KALY_TEST_POSTGRES_USER=postgres \
KALY_TEST_POSTGRES_PASSWORD=secret \
composer test:postgres
```

It covers transaction rollback after a constraint error, commit visibility from
a second connection, reset behavior, the sequence caveat and worker
invalidation after a cleanup failure. The database name must contain `test`
unless `KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1` is set. The script never starts
a database and is not part of the default suite.

Examples and their support classes live in `examples/` and are loaded through
`autoload-dev`; they run from a checkout, not from an installed dependency.
