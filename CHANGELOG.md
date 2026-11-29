# Changelog

## 0.1.0 — unreleased

First experimental release, ported from the validated `kaly-test` spike commit
`db1c016629ef962eb127d1b443d4952c1ea7d42e`.

### Added

- PHP test definitions returning `TestDefinition` values, with positional and
  named datasets and skip reasons.
- Typed assertions through `expect()`; no dynamic call forwarding.
- Explicit resources with `Scope::Test` and `Scope::Worker`, lazy acquisition,
  dependency planning and ordered cleanup.
- Dependency-driven planning that refuses partial datasets, untyped or
  unsupported parameters, container injection, circular dependencies and
  Worker-to-Test dependencies.
- Worker invalidation after a failed acquisition or a Test cleanup failure.
- `Runtime::invoke()` for using the same composition outside the runner.
- `kaly-tests` CLI with full runs, `--changed[=REF]`, `--plan`, filters, tags,
  failure history, bootstrap loading and JSON reports.
- Convention-based selection with directory maps, transitive module dependency
  propagation, invalidation paths and conservative fallback to a full run.
- Independent engine and selection contract harness.
- Opt-in PostgreSQL contract check.

### Known limits

- Sequential execution only; no parallelism, success cache or coverage.
- Selection is convention-based, not sound impact analysis.
- No PHPUnit compatibility layer, native mocking or framework adapter.
- Silent resource corruption cannot be detected by the engine.
- The JSON report uses `schemaVersion: 1` and is not a frozen compatibility
  promise during `0.x`.

### Verification

- 131 engine checks and 76 selection checks with assertions on and off.
- 10 PostgreSQL checks against a disposable PostgreSQL 16 database.
- Verified locally on PHP 8.3.6 with Kaly DI 0.6.1, and with Kaly DI 0.4.0 for
  the contract suite. The CI workflow declares PHP 8.3/8.4/8.5 and Kaly DI
  0.4/0.6.
