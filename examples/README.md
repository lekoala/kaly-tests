# Examples

These examples are runnable from a development checkout of this repository.
They rely on the package's `autoload-dev` mapping for the `Kaly\Tests\Examples`
classes, so they are **not** directly executable from
`vendor/lekoala/kaly-tests/examples` after installing the package as a
dependency. A consuming project defines its own resources and test classes.

```sh
composer install

# The invitation domain used by the README: a real service, explicit
# composition, test-scoped storage and worker-scoped immutable state.
php bin/kaly-tests --tests=examples/invitations
php bin/kaly-tests --tests=examples/invitations --workers=4
php bin/kaly-tests --tests=examples/invitations --changed --plan
php examples/exploration/invitations.php

# A test file with no external dependency.
php bin/kaly-tests --tests=examples/basic

# Resource factories, datasets and per-case cleanup.
php bin/kaly-tests --tests=examples/resources
php bin/kaly-tests --tests=examples/resources --plan
php bin/kaly-tests --tests=examples/resources --filter=Price

# The same composition outside the runner.
php examples/exploration/runtime.php
```

## PostgreSQL

The PostgreSQL example needs a disposable database. There is no default DSN:
the provider refuses to connect without `KALY_TEST_POSTGRES_DSN`, and it refuses
a database whose name does not contain `test` unless
`KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1` is set. The guard runs before its first
`CREATE` or `TRUNCATE`. The provider still creates and truncates its own
`kaly_users` table, so never point it at a database whose data matters.

```sh
KALY_TEST_POSTGRES_DSN='pgsql:host=127.0.0.1;port=5432;dbname=kaly_tests' \
KALY_TEST_POSTGRES_USER=postgres \
KALY_TEST_POSTGRES_PASSWORD=secret \
php bin/kaly-tests --tests=examples/postgres
```

On Windows PowerShell, set the variables with `$env:KALY_TEST_POSTGRES_DSN` (and
the other two) before running the command.

The opt-in `composer test:postgres` contract check covers rollback, constraint
errors, commit visibility, reset and sequence behavior against the same kind of
dedicated database.
