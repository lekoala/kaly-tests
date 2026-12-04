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
- Definition-level parallel scheduling with a per-worker file cache: under
  `--workers > 1`, the supervisor groups consecutive test definitions from the
  same file into small internal batches (`MAX_UNIT_CASES = 4`) while keeping a
  definition's dataset together. Splitting large files lets multiple
  workers share DB-heavy or slow files without changing the NDJSON protocol or
  exposing scheduling flags. Because multiple units may reference the same file,
  each worker caches per-file discovery and planning for its process lifetime
  (including failures, with no eviction) so a file declaring named classes or
  functions is never `require`d twice. As a consequence, static state shared
  between definitions in the same file is not shared across workers, and
  `Scope::Worker` resources are acquired once per consuming worker process.
  Unit granularity and dataset grouping remain internal strategies that may
  evolve in later releases without changing the public API.

These choices make selected runs and resource reuse possible; they do not prove
that tests are sufficient, that all resource implementations are isolated, or
that every convention is complete.

## Non-goals

Current explicit non-goals are PHPUnit/Pest compatibility, native mocking,
coverage instrumentation, automatic call-graph dependency analysis, mutation
testing, distributed worker infrastructure, a plugin framework, editor or MCP
integrations and a framework-specific core. New behavior should follow
demonstrated friction in applications.

Parallel execution, structured events and portable validation evidence are
implemented features, but portable evidence remains experimental rather than
production-proven. The earlier local success-cache spike is historical research
and was abandoned in favor of explicit durable evidence; it is not a hidden
feature or compatibility promise.

## Provenance

The engine was imported from the validated historical spike. The exact source
commit, imported paths and import evidence are kept in the development
repository's `CONTRIBUTING.md` for maintainers.

## Evidence and limits

Local verification covered PHP 8.3 through 8.6, both declared Kaly DI series,
the contract suite with assertions enabled and disabled, a disposable
PostgreSQL 19 database, the examples, and an archive installed in a clean
Composer consumer. Exact counts and dates belong to the release record, not to
this design document.

The historical experiments support the resource model and selection-before-discovery.
They do not establish a universal speed advantage, sound impact analysis,
long-term maintenance savings, Doctrine-specific support or concurrency
support. The CI workflow declares PHP 8.3, 8.4, 8.5 and 8.6 with Kaly DI 0.4 and
0.6; local runs do not substitute for that matrix.
