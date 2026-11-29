# Design and boundaries

Kaly Tests is a small dependency-driven validation runtime, not a feature-for-feature clone of PHPUnit.

## Execution model

1. Identify candidate files (full run or workspace selection).
2. Load their PHP definitions; do not initialize resources.
3. Validate signatures, datasets and the resource dependency graph.
4. Acquire only requested resources in dependency order.
5. Invoke scenarios; release Test resources and finally Worker resources.
6. Report failures, including lifecycle failures, and maintain unresolved failure history where appropriate.

The planner owns the contract; the invocation dependency must not silently resolve additional test arguments. Runtime uses the same composition independently of the test runner. The engine does not need to understand the semantic nature of a database, mailer, HTTP client or other resource.

## Design decisions

- PHP definitions instead of global registration or class inheritance: discovery can be separate from execution.
- Explicit resource signatures instead of implicit application boot: dependencies are visible before acquisition.
- Two scopes instead of a database-specific hook system: expensive preparation can be shared while scenario isolation is expressed by resource composition.
- File/module selection instead of mandatory coverage or AST analysis: project conventions are cheap and can include non-PHP inputs. Unknown impact widens rather than narrows the run.
- An independent contract harness initially: the runner should not be the sole judge of its own correctness.

These choices make selected runs and resource reuse possible; they do not prove that tests are sufficient, that all resource implementations are isolated, or that every convention is complete.

## Non-goals

For 0.1: parallel execution, native mocking, coverage instrumentation, PHPUnit compatibility, success caching, custom static analysis, plugin architecture, framework-specific core and automatic provider discovery. New behavior should follow demonstrated friction in applications.

## Evidence and research

The historical spike remains in its original repository. Its reported experiments support the resource model, including PostgreSQL rollback/commit/reset, and selection before discovery. They do not establish a universal speed advantage, sound impact analysis, long-term maintenance savings or Doctrine/concurrency support. If a product-facing research summary is added, cite the exact historical commit and methodology; distinguish observations from contracts.
