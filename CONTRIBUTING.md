# Contributing

The product is intentionally small. Start with [AGENTS.md](AGENTS.md) and
[design.md](docs/design.md). For a change, describe the actual problem and its
expected contract before proposing a new API.

## Setup

```sh
composer install
composer test
composer test:no-assertions
```

`composer test` runs the independent contract harness in `tests/contracts/`.
`composer test:no-assertions` forwards `zend.assertions=-1` to both harnesses.

PostgreSQL integration is opt-in and needs an explicit disposable database:

```sh
KALY_TEST_POSTGRES_DSN='pgsql:host=127.0.0.1;port=5432;dbname=kaly_tests' \
KALY_TEST_POSTGRES_USER=postgres \
KALY_TEST_POSTGRES_PASSWORD=secret \
composer test:postgres
```

The script never starts a database, refuses a database name without `test`
unless `KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1` is set, and truncates only its
own `kaly_users` table.

Mago is configured in `mago.toml`, but it is not a release gate yet. `includes`
adds `vendor/` to symbol resolution without analyzing it, the contract harnesses
use separate namespaces, and the resource container imports `Closure`; those
tooling artifacts are fixed. The remaining findings are genuine complexity and
type/flow diagnostics in the imported engine and in the CLI/history
coordination added in 0.1.1: 26 lint errors and 81 analyze errors with Mago
1.61.0 at the 0.1.1 release. Fixing them is a separate, deliberate change, not
a reformat of the import. Do not add another analyzer in the meantime.

## Provenance and verification record

The engine was imported from the historical `kaly-test` spike:

| Item | Value |
| --- | --- |
| Repository | `kaly-test` (local checkout; no remote configured) |
| Branch | `spike/dependency-driven` |
| Commit | `db1c016629ef962eb127d1b443d4952c1ea7d42e` |
| Commit subject | `phase 5: prepare the experimental 0.1 surface and documentation` |
| Imported paths | `spike/src/` to `src/`, `spike/bin/kaly-tests` to `bin/kaly-tests` |

The pre-port baseline was 131 engine checks and 76 selection checks. The import
reproduced those counts, then adapted paths, namespace, binary resolution and
packaging. The 0.1.1 reliability fixes add 64 engine checks and 114 selection
checks; the imported engine behavior is otherwise unchanged.

Local verification on 2026-11-29 used PHP 8.3.6, 8.4.1, 8.5.13 and 8.6.0 with
Kaly DI 0.4.0 and 0.6.1: 195 engine checks and 190 selection checks with
assertions on and off, 10 PostgreSQL 19 checks, and an archive installed in a
clean Composer consumer. The GitHub CI matrix remains a separate gate.

## Scope

Keep changes narrowly scoped: separate behavior changes from formatting, file
moves and documentation. Add a regression test for a demonstrated defect rather
than duplicating every implementation branch. Include reproducible steps,
skipped checks and compatibility impact in the review. Public changes require
documentation and a changelog entry.

Examples under `examples/` rely on `autoload-dev` and are runnable from a
checkout, not from an installed dependency. Do not add example support classes
to the package autoload.

The release process is described in [docs/release-process.md](docs/release-process.md).
No automatic publication workflow is provided.
