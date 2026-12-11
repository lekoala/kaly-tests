# Tests

The repository uses a deliberately hybrid verification architecture:

1. `tests/contracts/` is the independent trust foundation. These harnesses use
   plain PHP checks, explicit process exits, temporary fixtures and real CLI
   invocations. They do not use Kaly Tests assertions or execution machinery to
   judge the runner's own foundational behavior.
2. `tests/unit/` is a small native self-test suite written with ordinary Kaly
   Tests definitions. It covers component-level behavior where datasets,
   exact targeting and explicit resource composition reduce maintenance cost.
3. Black-box CLI contracts remain independent even when they exercise behavior
   that also has component-level native coverage.

Run the independent contracts first and the native self-tests second.
Maintainer and CI verification must use this complete fresh inventory; do not
use changed-only selection to decide whether this repository's own runner
regressions need execution.

```sh
php tests/run.php                                      # independent contract harnesses
php bin/kaly-tests --tests=tests/unit                  # native self-tests
php -d zend.assertions=-1 tests/run.php                # contracts without assertions
php -d zend.assertions=-1 bin/kaly-tests --tests=tests/unit
```

`test-contracts`, `test-unit`, `test` and `test-no-assertions` are semantic
names for these compositions, not mandatory task-runner targets. Direct
invocation remains the canonical repository validation path.

`tests/run.php` forwards the current `zend.assertions` value explicitly to each
contract child process, and the explicit `-d zend.assertions=-1` runner
invocation forwards the same setting to the native runner. Every contract
harness must print exactly one `KALY_CONTRACT_COMPLETE name=<harness> checks=<count>` marker before a
successful exit. The supervisor rejects a missing or duplicate marker and a
zero-check harness unless the marker carries an explicitly authorized skip
reason.

## Contract harness support

`tests/contracts/Harness.php` contains only the independent assertion helpers
and harness ownership state. Runner-neutral temporary directory, fixture file,
cleanup and process primitives live in `tests/Support/Primitives.php` so the
native test resources use exactly the same small implementation. Process output
is captured in files rather than drained from pipes, preserving the Windows
pipe-buffer precaution. Cleanup handles symbolic links before permissions so
external targets are never traversed or chmodded.

## Native self-tests

The native suite currently covers representative pure component behavior:

- Markdown catalog parsing, including malformed scenario identifiers.
- Selection behavior over real temporary Git repositories, with repository
  creation and cleanup expressed as an explicit test resource.

Migrated redundant checks are removed from the contract harnesses. Checks that
protect assertion correctness, discovery, planning, execution, worker crash
semantics, IPC, exit codes, output artifact integrity and other false
green prevention mechanisms remain independent.

## PostgreSQL

`tests/postgres.php` is opt-in and needs an explicit disposable database:

```sh
KALY_TEST_POSTGRES_DSN='pgsql:host=127.0.0.1;port=5432;dbname=kaly_tests' \
KALY_TEST_POSTGRES_USER=postgres \
KALY_TEST_POSTGRES_PASSWORD=secret \
php tests/postgres.php
```

It covers transaction rollback after a constraint error, commit visibility from
a second connection, reset behavior, the sequence caveat and worker
invalidation after a cleanup failure. The database name must contain `test`
unless `KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1` is set. The script never starts
a database and is not part of the default suite.

Examples and their support classes live in `examples/` and are loaded through
`autoload-dev`; they run from a checkout, not from an installed dependency.
