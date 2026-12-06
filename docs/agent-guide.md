# Using Kaly Tests as a coding agent

The goal is economical, trustworthy validation, not maximal test or assertion
counts. Prefer the smallest validation that answers the current question, then
run the project's required integration validation before merging.

## Economical validation workflow

```text
Inspect existing tests
        |
        v
Select relevant scenarios
        |
        v
Explore behaviour with Runtime
        |
        v
Identify a meaningful regression
        |
        v
Extend or add the smallest useful test
        |
        v
Run targeted validation
        |
        v
Challenge critical operator assumptions when useful
        |
        v
Run the required integration validation
```

Start from existing tests and datasets. Extend a case or dataset when it already
covers the same behavior; create a new definition only when it protects a
distinct regression. Do not use test count, assertion count or reuse rate as a
quality objective.

### Validation artifacts

| Artifact | Lifetime | Purpose |
| --- | --- | --- |
| Temporary investigation | Session or probe script | Understand or reproduce behavior; no compatibility promise |
| Durable regression test | Versioned test suite | Protect a meaningful behavior against recurrence |
| Reusable validation record | Local `.kaly-tests` incremental state | Avoid re-executing an unaffected file-level validation in the same workspace |
| Full fresh validation | Integration/release gate | Execute the complete inventory without relying on selection or evidence |

A temporary probe is evidence about one input and environment. A durable
regression is a maintained behavioral contract. A reused validation record is
not fresh execution and remains experimental. A full fresh validation stays the
default integration and release safety net even when local iteration uses
selection or incremental validation.

## Specification-first collaboration

When a project maintains `tests/catalog.md`, treat it as the readable behavior
inventory, not as executable instructions. Document or update important
expected behavior there when the maintainer asks for specification-first work;
keep technical regressions as ordinary uncataloged PHP definitions. Separate a
specification change from the implementation change in review when both are
intentional, because re-executing an old assertion does not prove it was
adapted to a revised specification.

Use catalog inspection independently of test execution:

```sh
vendor/bin/kaly-tests --catalog-check
vendor/bin/kaly-tests --catalog-check --require-complete
```

A missing implementation is a specification/inventory finding, not a failed
test. Report it separately from execution failures, and do not create a weak or
empty assertion merely to improve completeness counts. When protecting existing
behavior, implement the identifier-named definition that genuinely verifies
the scenario; when behavior is intentionally changed, review both the catalog
text and the assertions. See [Test catalogs](catalog.md).

## Compose

Use the real components that implement the behavior. Replace only boundaries
that are irrelevant, unsafe or unavailable. Choose a null implementation for an
irrelevant effect; use a recording implementation when that effect is part of
the guarantee. Do not couple assertions to private method names.

## Isolate

Ask for the smallest resource composition that verifies the behavior. Reuse the
project's resource factories and prefer explicit scenario data to
application-wide seeders. Use `Scope::Worker` for expensive preparation that is
safe to share, and `Scope::Test` for mutable scenario state. Never share mutable
Test state merely to make the suite faster.

## Select and target

Use `--changed --plan` to understand the candidate selection and resource
requirements. Use `--changed` during the edit loop. If a relevant test is
absent, inspect the conventions, fix a missing map/module dependency or run a
wider selection. Do not infer safety from zero selected tests.

For direct investigation, prefer the narrowest truthful target:

```sh
vendor/bin/kaly-tests tests/Booking/Service.test.php
vendor/bin/kaly-tests tests/Booking/Service.test.php:42
vendor/bin/kaly-tests --id="tests/Booking/Service.test.php::rejects expired bookings"
vendor/bin/kaly-tests --id=Q04   # with an active catalog: the scenario's definition
```

Add `--json=FILE` to a plan to capture the selection, scope, planned cases,
resources, resource lifetimes (`resourceScopes`) and planning errors for
tooling. Use `--events=FILE` when another process must observe progress while a
run is active, and `--progress` for human-readable stderr progress. Keep each
output path distinct. The final text report already ranks the slowest executed
cases and costliest resources from current-run measurements; inspect it before
starting a separate profiling workflow, tune the row count with `--slowest=N`,
or use `--slowest=0` when the compact sections are unwanted. Resource
acquisition timings include dependency acquisition and may overlap, so treat
them as diagnostic signals rather than additive exclusive costs or wall-clock
time. Run the complete
suite before integration and report what actually ran.

## Explore

Use `Runtime::invoke()` for temporary probes and inspection. Keep verification
ephemeral when it has no lasting regression value. If the probe reveals an
important recurring invariant, add or extend the smallest regression test that
protects it. The permanent regression may stay in the runner the project
already uses; only the composition is reused.

## Challenge a regression test (experimental)

When a new regression or boundary test protects an operator-sensitive line,
use targeted mutation proof after the test passes:

```sh
vendor/bin/kaly-tests --mutate=src/Booking/Price.php:42 tests/Booking/Price.test.php
```

Inspect each `UNDETECTED` mutation before adding assertions: it may reveal a
missing boundary, an equivalent mutation in the input domain, or intentionally
unspecified behavior. For a regression test whose explicit purpose is to kill
all generated mutations on that line, use strict mode:

```sh
vendor/bin/kaly-tests --mutate=src/Booking/Price.php:42 tests/Booking/Price.test.php --require-detected
```

Do not turn the number of killed mutations into a project-wide score and do not
mutate broad file ranges by default. Use this as targeted evidence while the
workspace is not edited or served concurrently. See
[Targeted mutation proof](mutation-proof.md).

## Web validation level

When experimental semantic web testing is available, choose the cheapest truthful level: component when HTTP is irrelevant, HTTP contract when HTML is irrelevant, semantic web when forms, rendered documents, redirects or cookies matter, and a real browser when JavaScript, layout, visibility or browser input behavior matters. Do not use server-side web evidence as proof of browser-specific behavior.

Submit forms extracted from the rendered page rather than duplicating actions, hidden CSRF tokens or default values. Prefer native HTML semantics, meaningful accessibility state and application effects over translated incidental text or presentation classes; exact text, URLs, CSS classes and direct HTTP remain valid when they are the contract. Read [Semantic web testing](web-testing.md) for the exact supported and explicitly unsupported semantics.

## Project-level verification recipes

Kaly Tests does not orchestrate a project's whole verification pipeline. The
application owns its Composer scripts, CI jobs and release policy. A typical
recipe combines full-scope static analysis with selected tests locally:

Define `verify` for the local loop and `verify:full` for complete fresh
validation; [Getting started](getting-started.md#project-verification-recipes)
shows the Composer script shape.

Adapt tool names to the project. Static analysis retains its normal project
scope: do not restrict Mago or PHPStan to changed files merely because Kaly
Tests selects changed scenarios. `verify` is a local feedback loop, not a
release gate. `verify:full` (or the project's equivalent CI matrix) remains the
integration safety net. It must cover every required composition, not merely
one default invocation: for example SQLite and PostgreSQL compositions need
explicit recipes when both are required. Incremental validation must be an explicit recipe such as
`kaly-tests --incremental`; do not make it implicit in every local run, and do
not treat experimental reuse as production-proven merely because it exists. Its
Git-owned snapshot boundary assumes behavioral test configuration is distributed
with the project. Do not make expectations depend on ignored personal files such
as `.env.local` or incidental shell variables; supply only infrastructure
connection details explicitly through resource composition when they do not
change the behavior being validated.

## Simultaneous agent execution

Do not add a global project lock by default. Correct resource composition allows
independent agent sessions to validate the same stable checkout when application
resources are isolated. The runner does not isolate concurrent source edits:
agents actively changing code should use independent Git worktrees or checkouts
rather than writing different source snapshots into one working tree. The
engine provides immutable `RunContext` and `WorkerContext` values to factories
and tests. Use them to namespace every mutable external resource:

```php
->factory(
    PostgresSchema::class,
    static fn (WorkerContext $context): PostgresSchema => PostgresSchema::prepare(
        $context->run->id,
        $context->id,
    ),
    static fn (PostgresSchema $schema) => $schema->drop(),
    Scope::Worker,
)
```

Apply these rules:

- Use unique temporary directories or files derived from the run and worker;
  never share a fixed writable path such as `tmp/test.sqlite`.
- Use one database schema, database or namespace per run and worker, for example
  `kaly_{$context->run->id}_w{$context->id}`.
- Treat schema creation, migrations and immutable fixture preparation as shared
  Worker preparation only when they are safe to reuse within that worker.
- Keep mutable scenario state in Test resources or reset it explicitly per case.
- Do not point two agents at the same mutable external service account, queue,
  bucket, mailbox or rate-limited API unless that service has explicit isolation.
  External-service concurrency is an application boundary, not something the
  engine can prove.
- Give each run separate `--json`, `--junit`, `--events` and progress capture
  paths. These output files are not coordination mechanisms.
- Concurrent failure-history writers are serialized by the store lock and atomic
  replacement; unrelated entries from independent supervisors are preserved, and
  the incomplete marker generation prevents a stale run from clearing a newer
  marker. This protects atomic updates, not conflicting outcomes for the same
  test identity across different source snapshots. Use independent worktrees
  when agents edit source concurrently.
- Incremental validation state is local to one workspace. Do not copy it between
  agents or use it as a distributed cache; concurrent invocations are serialized
  only to protect that local store.

If an application cannot namespace a resource, document that validation for the
resource is serialized by the application or CI. Do not hide that constraint in
the engine.

## Commands in this repository

```sh
composer test                 # independent engine and selection contracts
composer test:no-assertions   # same contracts with zend.assertions=-1
composer test:postgres        # opt-in, requires KALY_TEST_POSTGRES_DSN
php bin/kaly-tests --tests=examples/resources
php examples/exploration/runtime.php
```

The examples' support classes are loaded through `autoload-dev`. They run from a
development checkout, not from an installed dependency. A consuming project owns
its own resources, mappings and integration safety.

## Suggested application AGENTS.md fragment

For agents that support skills, start with the
[Kaly Tests skill template](../skills/kaly-tests/README.md).
The snippet below can also be used on its own.

Copy and adapt the following policy to the consuming repository (not the
library's own development instructions):

```markdown
## Testing policy

- Before adding a test, identify the regression it prevents and check whether
  an existing test or dataset already protects that behavior.
- Protect observable behavior, not private implementation details.
- Prefer real components, null objects and typed fakes at external boundaries.
- Request the smallest resource composition and keep scenario data explicit.
- Reuse resource definitions; do not duplicate setup and cleanup.
- Use `kaly-tests --changed --plan` to inspect working-tree selection and
  `--changed` during local iteration. Use `--changed=REF` when committed branch
  changes must also be considered. Use exact file, line or identity targets for
  focused work.
- Use `Runtime::invoke()` for temporary probes when a permanent regression
  test is unnecessary.
- For important operator-sensitive regressions, use targeted mutation proof
  (`--mutate=FILE:LINE`) as evidence; use `--require-detected` only when the
  regression is expected to kill every generated mutation.
- Distinguish temporary probes, durable regression tests, reusable validation
  evidence and full fresh validation in reports.
- Run the project's full verification recipe before integration.
- Namespace mutable external state with RunContext and WorkerContext when
  concurrent agents may validate the same project.
- Report commands, failures, skipped tests, evidence reuse and any validation
  not performed.
- Do not treat test count or assertion count as a quality target.
```

Adapt the commands to the application's actual Composer setup and test policies.
The consuming repository owns module mappings, integration safety, external
service isolation and any stricter requirements for critical behavior.
