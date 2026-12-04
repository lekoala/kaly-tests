---
name: kaly-tests
description: Design and run application validation with lekoala/kaly-tests in PHP projects. Use for regression tests, resource composition, temporary Runtime probes, changed-file selection, or reviewing validation results in a consuming project.
---

# Validate applications with Kaly Tests

Follow the application's repository instructions and CI policy. Read its
Composer scripts, installed Kaly Tests version, existing tests and datasets, and
the resource, bootstrap and selection configuration relevant to the task. Use
the installed runner's `--help` and package documentation under
`vendor/lekoala/kaly-tests/docs/` (adjust for a custom Composer vendor directory).
Start with `public-api.md` when checking which commands or APIs are available.

Identify the observable behavior at risk and the smallest check that exercises
the relevant dependencies and failure mode. Look for an existing case or
dataset to extend before adding a regression. Account for setup, cleanup and
maintenance when choosing between a focused test and a larger composition.

## Compose and isolate

- Reuse the project's resource definitions and keep scenario data explicit.
  Exercise the real components that implement the behavior. Use a null object for
  an irrelevant effect or a typed fake when you need to observe an external
  effect without performing it.
- Return definitions from test files and request resources through typed
  parameters. Keep application boot, fixture setup and acquisition in the
  resource lifecycle so the runner can discover and plan tests without them.
- Use `Scope::Test` for mutable case state and `Scope::Worker` for preparation
  that is safe to share within a worker. Worker resources can depend only on
  other Worker resources and built-in contexts. Returning a shared object from
  a Test factory does not reset its state.
- Use disposable external state. Where supported, use `RunContext` and
  `WorkerContext` to give concurrent runs and workers distinct namespaces.
  Reset mutable state for each case and arrange cleanup for partial setup as
  well as successful acquisition. Read the installed `resources.md` when
  changing resource lifetimes or cleanup.

## Explore and protect meaningful regressions

Use `Runtime::invoke()` with the same resource definitions for a temporary probe
outside test discovery. Reproduce the input and observe the result or invariant
directly. Keep the probe temporary when it answers a one-off question. If the
investigation reveals a regression worth protecting, add or extend a test in the
runner the project already uses for that behavior. When practical, verify that
the regression fails for the expected reason before the fix. See the installed
`exploration.md` for a probe example and its lifecycle.

## Select and verify

Use the project's scripts and the installed runner's supported targeting options
for focused diagnosis. Use `--changed --plan` to inspect candidate cases and
resources, then `--changed` to execute the selection when it covers the behavior.
Use `--changed=REF` when the selection should include committed branch changes.
If the plan omits a relevant case or the dependency mapping is uncertain, check
the mappings and widen the run. An empty plan provides no execution evidence.
See the installed `selection.md` for fallback and failure-history behavior.

Run the project's required integration checks across all required compositions.
Safety nets such as the full fresh suite and the project's static analysis keep
their normal scope even during work that uses changed-file selection locally.

## Optional catalogs and validation evidence

- If the project uses a supported test catalog, follow its scenario identifier
  conventions. Keep the catalog's behavioral intent and the PHP assertions in
  sync. Use the installed `catalog.md` for the supported inspection command.
  A missing implementation is an inventory finding. An implemented entry still
  needs assertions and execution to establish what was verified.
- If the project explicitly enables experimental portable validation evidence,
  read the installed `validation-evidence.md` before declaring inputs or
  accepting reuse. Prefer fresh execution when input equivalence is uncertain.
  Follow the project's trusted CI policy for publication.

Report which commands ran, which behavior and compositions they covered, and
the results. Call out failures, skipped or risky cases, and required checks you
could not run. When applicable, distinguish catalog findings and reused results
from fresh execution.
