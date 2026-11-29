# Design and boundaries

Kaly Tests is a small dependency-driven validation runtime, not a feature-for-feature
clone of PHPUnit.

## Execution model

1. Identify candidate files (full run or workspace selection).
2. Load their PHP definitions; do not initialize resources.
3. Validate signatures, datasets and the resource dependency graph.
4. Acquire only requested resources in dependency order.
5. Invoke scenarios; release Test resources and finally Worker resources.
6. Report failures, including lifecycle failures, and maintain unresolved failure
   history where appropriate.

Discovery may load definitions but must not boot the application, acquire
resources, perform fixture setup or execute tests. Definition files are
deterministic and free of output and setup side effects by contract; PHP
`require` is not a sandbox. The planner owns signature, dataset and resource
validation and resolves the graph before acquisition. There is no implicit
resolution at invocation and no hidden autowiring of undeclared resources.

The invocation dependency must not silently resolve additional test arguments.
Runtime uses the same composition independently of the test runner. Runner and
Runtime share an internal one-case `Invocation` lifecycle for argument
composition, callback invocation and Test cleanup; the runner owns reporting
and the worker lifetime. The engine does not need to understand the semantic
nature of a database, mailer, HTTP client or other resource.

## Design decisions

- PHP definitions instead of global registration or class inheritance:
  discovery can be separate from execution.
- Explicit resource signatures instead of implicit application boot:
  dependencies are visible before acquisition.
- Two scopes instead of a database-specific hook system: expensive preparation
  can be shared while scenario isolation is expressed by resource composition.
- File/module selection instead of mandatory coverage or AST analysis: project
  conventions are cheap and can include non-PHP inputs. Unknown impact widens
  rather than narrows the run.
- An independent contract harness: the runner should not be the sole judge of
  its own correctness.
- A required cleanup path: success, assertion failure, exception and partial
  acquisition all release resources. A Test cleanup failure invalidates Worker
  resources; later worker-dependent cases are refused.

These choices make selected runs and resource reuse possible; they do not prove
that tests are sufficient, that all resource implementations are isolated, or
that every convention is complete.

## Non-goals

For 0.1: parallel execution, native mocking, coverage instrumentation, PHPUnit
compatibility, success caching, proprietary call-graph analysis, plugin
architecture, framework-specific core and automatic provider discovery. New
behavior should follow demonstrated friction in applications.

## Provenance

The validated engine was imported unchanged from the historical spike:

| Item | Value |
| --- | --- |
| Repository | `kaly-test` (local checkout; no remote configured) |
| Branch | `spike/dependency-driven` |
| Commit | `db1c016629ef962eb127d1b443d4952c1ea7d42e` |
| Commit subject | `phase 5: prepare the experimental 0.1 surface and documentation` |
| Imported paths | `spike/src/` to `src/`, `spike/bin/kaly-tests` to `bin/kaly-tests` |

The pre-port baseline was reproduced on the historical checkout: 131 engine
checks and 76 selection checks passed. The import reproduced those counts, then
adapted paths, namespace, binary resolution and packaging. Later regression
fixes added 22 engine checks and 28 selection checks; the imported engine
behavior is otherwise unchanged.

## Evidence and limits

Local verification on 2026-11-29 used PHP 8.3.6, 8.4.1, 8.5.13 and 8.6.0 with
Kaly DI 0.4.0 and 0.6.1:

- `composer test`: 153 engine checks and 104 selection checks.
- `composer test:no-assertions`: the same checks with `zend.assertions=-1`
  forwarded to both child harnesses.
- `composer test:postgres` against a disposable PostgreSQL 19 container: 10
  checks covering a constraint error, rollback, commit visibility from a second
  connection, reset, the sequence caveat and worker invalidation after a cleanup
  failure. The example provider refuses a missing DSN and a non-disposable
  database name before its first write.
- The examples and a clean Composer consumer were verified against the packaged
  binary. The distribution archive was installed in a second consumer.

The historical experiments support the resource model and selection-before-discovery.
They do not establish a universal speed advantage, sound impact analysis,
long-term maintenance savings, Doctrine-specific support or concurrency
support. The CI workflow declares PHP 8.3, 8.4, 8.5 and 8.6 with Kaly DI 0.4 and
0.6; local runs do not substitute for that matrix.
