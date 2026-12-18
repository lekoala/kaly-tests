# Design and boundaries

Kaly Tests is a small dependency-driven validation runtime, not a feature-for-feature
clone of PHPUnit.

## Execution model

1. Identify candidate files (full run or workspace selection).
2. Load their PHP definitions; do not initialize resources.
3. Validate signatures, datasets and the resource dependency graph.
4. Acquire only requested resources in dependency order.
5. Invoke scenarios; release Test resources and finally Worker resources.
6. Report failures, including lifecycle failures, from the fresh current run.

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

- PHP definitions without global registration, in functional or class-based
  form: discovery stays separate from execution. The declaration syntax is
  flexible, while composition, isolation, selection and reporting share one
  execution model.
- Explicit resource signatures instead of implicit application boot:
  dependencies are visible before acquisition. Class-based tests keep those
  signatures on test methods rather than moving acquisition into constructors,
  setup hooks or a service locator.
- Two scopes instead of a database-specific hook system: expensive preparation
  can be shared while scenario isolation is expressed by resource composition.
- File/module selection instead of mandatory coverage or AST analysis: project
  conventions are cheap and can include non-PHP inputs. Unknown impact widens
  rather than narrows the run.
- An independent contract harness: the runner should not be the sole judge of
  its own correctness.
- Explicit orchestration commands instead of interacting mode flags: ordinary
  validation is `run` (or the bare binary), `plan` inspects without execution,
  `catalog` inspects specification completeness, and `mutate` isolates targeted
  proof mechanics. Persistent validation memory remains outside the correctness
  boundary: no prior verdict may widen, narrow or prove a later run.
- Experimental web navigation as composition, not framework coupling: BrowserKit
  remains the single owner of cookies, redirects, current URL and history; Kaly
  adds only the in-process PSR-15 transport, strict document/form semantics and
  stale-state protection. JavaScript, layout and browser visibility remain
  outside this layer.
- Optional supervisor-only specification metadata: a Markdown catalog can name
  important behavior and support an independent implementation inventory, but
  workers never parse it and execution order, callbacks, identities, resources,
  IPC and JUnit compatibility are unchanged. Catalog completeness is therefore
  an inventory report, not an execution engine or a correctness proof.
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
coverage instrumentation, automatic call-graph dependency analysis,
project-wide mutation-testing campaigns or scores, distributed worker
infrastructure, a plugin framework, editor or MCP integrations and a
framework-specific core. Targeted lexical mutation proof is a narrowly scoped
surgical validation feature rather than a mutation-testing framework. New
behavior should follow demonstrated friction in applications.

Parallel execution and structured events are implemented features. There is no
incremental validation memory in the correctness model.

## Evidence and limits

The implementation is exercised across the supported PHP versions, the
supported Kaly DI dependency line, the contract suite with assertions enabled
and disabled, PostgreSQL integration, examples and clean consuming projects.
Exact counts and dates belong to maintainer release records, not to this design
document.

The architecture does not by itself establish a universal speed advantage,
sound impact analysis, long-term maintenance savings, framework-specific
support or safe concurrency for shared external services. The CI workflow
declares PHP 8.3, 8.4, 8.5 and 8.6; local runs do not substitute for that
matrix.
