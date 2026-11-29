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

### Fixed

- `Runtime::invoke()` keeps the callable error as the primary cause when the
  callable and cleanup both fail; the aggregated message lists the Test and
  Worker cleanup failures and the callable error remains `getPrevious()`.
- A failed Worker acquisition followed by a failing partial cleanup now reports
  both errors instead of hiding the cleanup failure in the invalidation reason.
- Only assertions made by the test body count: an assertion in a resource
  factory no longer makes an empty test pass.
- `--plan` no longer rewrites the failure history; it remains read-only.
- Selection ignores `.kaly-tests/`, so an untracked history file does not force
  a full run, and a support file moved out of the test directory widens the run.
- A bootstrap that throws is reported as a configuration error with exit `2`.
- The PostgreSQL example has no default DSN and applies the disposable-database
  guard inside the provider, before any `CREATE` or `TRUNCATE`.
- Repeated `module()` calls merge their dependencies instead of replacing the
  earlier declaration.
- Every matching `map()` contributes its target, and explicit invalidation
  paths take precedence over the documentation exclusion.
- A `.test.php` outside the configured test directories is warned about and
  ignored, matching the full-run inventory.
- Duplicate final case ids are refused at planning time, so one case cannot
  overwrite another's failure-history entry.
- The JSON report keeps `tests[].resources` and fails with exit `2` when the
  destination cannot be written, including an existing directory.

### Known limits

- Sequential execution only; no parallelism, success cache or coverage.
- Selection is convention-based, not sound impact analysis.
- No PHPUnit compatibility layer, native mocking or framework adapter.
- Silent resource corruption cannot be detected by the engine.
- The JSON report uses `schemaVersion: 1` and is not a frozen compatibility
  promise during `0.x`.

### Verification

- 153 engine checks and 104 selection checks with assertions on and off.
- 10 PostgreSQL checks against a disposable PostgreSQL 19 database.
- Verified locally on PHP 8.3.6, 8.4.1, 8.5.13 and 8.6.0, with Kaly DI 0.4.0 and
  0.6.1. The CI workflow declares PHP 8.3/8.4/8.5/8.6 and Kaly DI 0.4/0.6.
