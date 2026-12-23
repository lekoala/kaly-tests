---
name: kaly-tests
description: Design and run application validation with lekoala/kaly-tests in PHP projects. Use for regression tests, resource composition, temporary Runtime probes, changed-file selection, or reviewing validation results in a consuming project.
---

# Validate applications with Kaly Tests

Follow the application's repository instructions and CI policy. Discover the
project's actual task interface instead of assuming Composer scripts: inspect
repository documentation, CI commands, and any Make, Just, Task, Mise, other
task-runner or existing Composer script configuration. Read the installed
Kaly Tests version, existing tests and datasets, and the resource, bootstrap
and selection configuration relevant to the task. Use the installed runner's `--help` and
package documentation under `vendor/lekoala/kaly-tests/docs/` (adjust for a
custom Composer vendor directory).
Start with `public-api.md` when checking which commands or APIs are available.

Identify the observable behavior at risk and the smallest check that exercises
the relevant dependencies and failure mode. Look for an existing case or
dataset to extend before adding a regression. Account for setup, cleanup and
maintenance when choosing between a focused test and a larger composition.

Name the rule under test and keep its initial state, operation, expected result
and significant side effects visible in the test body; do not add helpers only
to shorten setup. For deadlines and intervals, use named dataset cases for the
values immediately before, exactly at and immediately after each boundary, plus
neighboring intervals and timezone transitions when they are relevant. For a
civil-day range, derive the start and exclusive end independently because local
midnight may not exist. Read the installed `writing-tests.md` for examples.

## Compose and isolate

- Reuse the project's resource definitions and keep scenario data explicit.
  Exercise the real components that implement the behavior. Use a null object for
  an irrelevant effect or a typed fake when you need to observe an external
  effect without performing it.
- Return definitions from functional test files, or use a concrete `TestCase`
  subclass in a `*Test.php` file when class naming or inheritance helps. In the
  object form, expose public instance methods named `test*` or marked with
  `#[Test]`, use `#[Dataset]` for static rows and request resources through
  typed method parameters. Do not use constructor injection, container access,
  setup hooks or assertions on `TestCase`. Keep shared abstract contracts in
  the same test file or in support files outside the `*Test.php` convention,
  loaded by autoload or explicit `require_once`; do not place a shared parent
  in another `*Test.php` file. Keep application boot, fixture setup
  and acquisition in the resource lifecycle so the runner can discover and plan
  tests without them.
- Use `Scope::Test` for mutable case state and `Scope::Worker` for preparation
  that is safe to share within a worker. Worker resources can depend only on
  other Worker resources and built-in contexts. Returning a shared object from
  a Test factory does not reset its state.
- For time-dependent behavior, prefer application code that accepts PSR-20
  `ClockInterface` over direct `time()` or current-time construction. When the
  installed version provides `Kaly\Tests\Resource\TestClock`, compose it as a
  Test-scope resource, expose the same instance through `ClockInterface`, and
  manipulate time explicitly with `set()` or `advance()`; never sleep to cross
  a boundary. Read the installed `temporal-tests.md` when available.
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

## Challenge important regressions

When the installed runner supports targeted mutation proof and a new regression
or boundary test protects an operator-sensitive implementation line, run it
after the test passes:

```sh
php vendor/bin/kaly-tests mutate src/Price.php:42 tests/Price.test.php
```

The target file must match the Git index: stage it first with `git add`. If the
command reports a difference, review `git diff` before staging, because a killed
proof may have left a mutation in the file.

Analyze `UNDETECTED` results before strengthening the test: they can be real
gaps, equivalent mutations or intentionally unspecified behavior. Use
`--require-detected` only when this regression is explicitly expected to kill
every generated mutation. Do not treat the ratio as a project-wide mutation
score. Mutation proof requires explicit targeting, executes sequentially with a
bounded subprocess timeout and must not run while another process edits or
serves the same workspace. Read the installed `mutation-proof.md` when available.

## Choose the web validation level

When the installed version documents semantic web testing, choose
the cheapest truthful level: component test when HTTP is irrelevant, HTTP
contract when HTML is irrelevant, semantic web test when forms, rendered
documents, redirects or cookies matter, and a real browser when JavaScript,
layout, visibility or browser input behavior matters. Do not use a semantic web
success as evidence for browser-specific behavior.

For a web test, submit forms extracted from the rendered page rather than
reconstructing their action, hidden CSRF values or default controls manually.
Prefer native HTML semantics, accessibility state and application effects over
translated incidental text or presentation classes:

| Fragile default | Preferred semantic proof |
| --- | --- |
| `text('main')->toContain('Product saved.')` | Verify the business effect and feedback channel |
| `count('.field-error')` | `document()->attribute('input[name="sku"]', 'aria-invalid')` |
| `formSelector('form.stack')` | `form('login')` when a stable native form name exists |
| Ordered field-name comparison | Unordered presence unless order is the contract |
| Manual valid POST reconstruction | Submission of the rendered form |
| Mandatory client construction in every fixture | `WebClient` as an ordinary dependent resource |

Text, CSS, translations and ordering are still correct assertions when they are
the explicit contract. Keep missing-CSRF, malformed constraint-violating,
mass-assignment and replayed submissions below the form API as explicit HTTP
contracts. Read `web-testing.md` for the exact supported and explicitly
unsupported form semantics before using the feature.

## Analyze tests with Mago

For a project that uses Mago, add the Kaly Tests package sources to the
existing `[source].includes` in `mago.toml`.

```toml
[source]
includes = ["vendor/lekoala/kaly-tests/**/*.php"]
```

## Select and verify

Use the project's discovered task interface for focused diagnosis, or invoke
`php vendor/bin/kaly-tests` directly when no project wrapper exists. When the
installed runner supports direct targets, pass a test file or `FILE:LINE`, or
use `--id=ID` with an exact case identity from the plan or report, including
any dataset suffix. Prefer these targets to rerunning the full suite or writing
a throwaway script while iterating.

Use `plan --changed` to inspect candidate cases and resources, then
`--changed` to execute the selection when it covers the behavior. Use
`--changed=REF` to include changes since the merge base with that Git ref.
If the plan omits a relevant case or the dependency mapping is uncertain, check
the mappings and widen the run. An empty plan provides no execution evidence.
Read the installed `selection.md` for impact, fallback and empty-selection behavior.

When tooling needs structured output, use `plan --json=FILE` for a plan and
`--events=FILE` for live execution events where supported. Use distinct files
for plans, run reports and events. Review the final text report's slowest-case
and resource-cost sections before starting separate profiling; where supported,
`--slowest=N` changes their row count and `--slowest=0` disables them. These
current-run measurements are reporting signals, not thresholds or persistent
performance history. Resource acquisition timings include dependency
acquisition and may overlap; do not treat them as additive exclusive costs or
total wall-clock time.

When shortening the text report, keep its end, for example with
`2>&1 | tail -n 20`; never keep only its beginning. Where the installed
`public-api.md` documents the closing verdict:

- the last line is `OK ...`, `FAILED ...` or `No tests selected (...)`, and
  failures are listed just above it;
- a pipe hides the runner's exit code, so rely on that last line. If neither
  form is present, the run did not complete: do not report it as passing;
- compare the counts in the verdict with the failures you can see. If some were
  cut, read more lines or use `--json=FILE` instead of guessing;
- `(partial: ...)` names what narrowed the run. Do not report it as full
  validation.

With an older installed version, check the exit code and do not cut the output.

Run the project's required integration checks across all required compositions.
Safety nets such as the full fresh suite and the project's static analysis keep
their normal scope even during work that uses changed-file selection locally.

## Fresh evidence

- Treat every verdict as fresh evidence for the explicit scope that produced
  it. Do not infer full-project validation from a scoped run, and do not rely on
  persistent validation memory: an interrupted, incomplete or failed run is not
  proof for a later invocation. Choose a wider or full scope explicitly when the
  impact boundary is uncertain.

Report which commands ran, which behavior and compositions they covered, and
the results. Call out failures, skipped or risky cases, and required checks you
could not run. When applicable, distinguish scoped execution from full fresh validation.
