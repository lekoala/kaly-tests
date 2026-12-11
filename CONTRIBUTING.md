# Contributing

The product is intentionally small. Start with [AGENTS.md](AGENTS.md) and
[design.md](docs/design.md). For a change, describe the actual problem and its
expected contract before proposing a new API.

## Setup

```sh
composer install
php tests/run.php
php bin/kaly-tests --tests=tests/unit
php -d zend.assertions=-1 tests/run.php
php -d zend.assertions=-1 bin/kaly-tests --tests=tests/unit
```

Repository validation uses direct PHP and Mago invocations. No task runner is
required in a development checkout or a consuming application.

To test a checkout from another local project, use a Composer `path` repository
pointing at the checkout and require `lekoala/kaly-tests` as `@dev`. This is a
contributor workflow; consuming projects should install the published Packagist
package.

`php tests/run.php` runs the independent contract harness in `tests/contracts/`.
The explicit `-d zend.assertions=-1` invocations forward that setting to both
harnesses.

PostgreSQL integration is opt-in and needs an explicit disposable database:

```sh
KALY_TEST_POSTGRES_DSN='pgsql:host=127.0.0.1;port=5432;dbname=kaly_tests' \
KALY_TEST_POSTGRES_USER=postgres \
KALY_TEST_POSTGRES_PASSWORD=secret \
php tests/postgres.php
```

The script never starts a database, refuses a database name without `test`
unless `KALY_TEST_POSTGRES_ALLOW_DESTRUCTIVE=1` is set, and truncates only its
own `kaly_users` table.

Mago is configured in `mago.toml` and is a CI gate for `mago analyze src`.
`mago lint` reports zero errors; its style and maintainability warnings remain
advisory. The maintainability metrics are configured as warnings, with a
constructor threshold for immutable value objects. `tests/` is excluded from
the analyzer because the contract harness spawns processes and decodes dynamic
JSON; its helpers are validated by execution. Run `php vendor/bin/mago lint`
and `php vendor/bin/mago analyze src` locally before committing. Do not add
another analyzer in the meantime.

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
packaging. The 0.1.1 reliability fixes add 64 engine checks and 120 selection
checks; the imported engine behavior is otherwise unchanged.

Local verification on 2026-11-29 used PHP 8.3.6, 8.4.1, 8.5.13 and 8.6.0 with
Kaly DI 0.4.0 and 0.6.1: 195 engine checks and 196 selection checks with
assertions on and off, 10 PostgreSQL 19 checks, and an archive installed in a
clean Composer consumer. The GitHub CI matrix remains a separate gate.

## Historical research and verification notes

### Evidence from the abandoned local-cache spike

The earlier local success-cache spike demonstrated conditional economic value. In its synthetic measurement of 100 cases, a hit run avoided 509.1 ms of execution for roughly 6.5 ms of fingerprinting plus reads when each case cost 5 ms; for very fast cases only 1.7 ms was avoided and the overhead was economically negative. That result justifies evidence reuse as a mechanism, but the local `.kaly-tests/success-cache/` store has been removed from the main path because portable durable evidence is the more useful model.

### Verified acceptance properties

The independent contract harness demonstrates reuse between independent Git checkouts after explicit notes fetch, reuse across an unrelated commit, invalidation on dependency/dataset/environment/template/JSON-fixture changes, selective invalidation while unrelated file evidence remains reusable, missing/escaping/parent-segment file dependency fallback, file mutation during execution, intermediate symlink and logical-resolution boundary behavior, non-implicit undeclared file reads, matching and mismatching explicit environment identities, missing/corrupt/untrusted evidence fallback, previous-failure and incomplete-marker execution in sequential and parallel verification, per-record original-producer trust filtering in sequential and parallel verification, parallel evidence production and reuse with multiple persistent workers, rejection of cross-mode equivalence, homogeneous/heterogeneous worker handling, worker mutable-environment drift, supervisor/worker dataset mismatch rejection, dependency mutation during worker startup, input mutation during parallel execution, worker cleanup failure publication prevention, explicit disabled-evidence and manifest-publication reporting, requested versus started worker reporting, failed-run publication prevention, mixed reused/executed event and assertion reporting, duplicate-result preservation, resource ineligibility, no local cache volume and no Git writes during verification. A disposable Alpine Docker container also reused evidence from a separate checkout without a shared cache volume.

### Parallel cost measurement

A disposable synthetic benchmark compared the base commit before this phase (`4d719fb`) with the hardened branch on the development container. Each configuration used 40 reusable pure cases in 8 files with 4 workers. Every case optionally slept for the stated cost; medians are wall-clock milliseconds for the full CLI process, so persistent-worker startup and file-based IPC are included. Trivial and 5/20 ms rows used three repetitions; the 50 ms row used two.

| case cost | base, no evidence | branch, no evidence | branch, evidence production | branch, evidence reuse |
| --- | ---: | ---: | ---: | ---: |
| trivial | 383 | 359 | 456 | 406 |
| 5 ms | 421 | 414 | 500 | 435 |
| 20 ms | 612 | 620 | 688 | 410 |
| 50 ms | 937 | 948 | 1089 | 462 |

The branch does not materially regress ordinary parallel execution, which is important because worker environment measurement is conditional and ordinary runs do not scan engine sources. Evidence production adds roughly 90-140 ms in this small fixture because inputs are fingerprinted before worker startup, verified again after startup, rechecked before publication and worker environments are measured. Evidence reuse does not help trivial cases because worker startup/IPC dominates; it becomes economically useful when individual cases cost tens of milliseconds. This mirrors the earlier cache-spike finding: evidence minimizes necessary revalidation, but it is not a promise that tiny synthetic cases finish faster.

These measurements are historical implementation evidence. They informed the
experimental evidence design but are not performance guarantees, release gates
or public documentation.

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
