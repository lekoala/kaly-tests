# Agent instructions — Kaly Tests

## 1. Mission and scope

Build a small dependency-driven test runner and resource runtime for PHP. Preserve the four principles: Compose / Isolate / Select / Explore. Optimize the total cost of validation, not the number of tests or the benchmark score.

This repository is a clean product repository. The historical spike is the source of validated behavior; it is not the target architecture for documentation or repository layout. Its exact commit is recorded in [CONTRIBUTING.md](CONTRIBUTING.md). Do not modify, push, merge or tag the historical repository. Do not publish this repository without explicit approval.

## 2. PHP and dependencies

- PHP 8.3 is the minimum unless the maintainer explicitly changes it. Use `declare(strict_types=1);` in PHP source and tests; use typed parameters, properties and returns. Prefer small concrete types, immutable definitions where appropriate and straightforward control flow.
- Keep Composer dependencies at zero mandatory packages beyond PHP itself. Resource resolution and invocation are engine-owned: `ResourceDefinitions::factoryDependencies()` is the single authoritative interpretation of factory signatures, shared by the planner and acquisition. Do not reintroduce an injector, a generic container or a second resolution path; application containers (Kaly DI, Symfony DI, any PSR-11) remain consumer-side composition choices inside factories, never engine dependencies.
- No generic container/service-locator injection into tests. No new dependency, interface, abstraction or framework integration without a demonstrated use case.
- Use Mago for lint/analysis with the configuration in `mago.toml`. Do not add a second formatter or analyzer simply to satisfy a checklist. Do not suppress real diagnostics or split classes only to satisfy complexity thresholds. Maintainability warnings are review triggers, not decomposition targets: prefer familiar PHP, explicit control flow and meaningful intermediate variables over a shorter expression or a new private method.
- English for code, CLI messages, public docs, comments, commit messages and test names. Preserve source license notices.

## 3. Architectural rules

- Definitions are returned by functional PHP files or declared by class-based `TestCase` methods. Discovery may load definitions but must not boot the application, acquire resources, perform fixture setup, instantiate test cases or execute tests. Definition files must be deterministic and free of output and setup side effects by contract; PHP `require` is not a sandbox.
- The planner owns signature, dataset and resource validation and resolves the dependency graph before acquisition. No implicit resolution at invocation; no hidden autowiring of undeclared test resources. Do not rely on PHP `assert()` for correctness.
- `Scope::Test` is the default. A Worker resource is lazily acquired, reused within that worker and released at the end. A Worker resource must not depend on a Test resource. Keep resources agnostic to framework, DB, HTTP or other implementation details.
- Cleanup is required on success, assertion failure, exceptions and partial acquisition. Preserve the primary error and report secondary cleanup errors. An explicit Test cleanup failure invalidates Worker resources; subsequent worker-dependent cases must be refused. Independent pure cases may continue. Never claim to detect silent corruption.
- Keep `Runtime` independent of test reporting and CLI. It must use the same composition and cleanup rules outside the runner.
- Selection happens before test-file discovery. Combine mappings with module dependency propagation. Unknown or ambiguous changes widen selection; never silently discard tests because static information is absent. A run verdict is fresh evidence for its explicit scope only; there is no failure history or validation memory. Full runs remain the CI safety net.

## 4. Testing policy for this repository

Before adding a test, identify the regression it prevents, check whether an existing case already protects it and choose the smallest reliable composition. Protect externally observable contracts rather than private method names. Extend existing cases or datasets when appropriate. Keep scenarios deterministic, and use real temporary Git repositories for Git behavior. Prefer typed fakes and null objects for external boundaries; no dynamic mocking infrastructure.

The independent contract harness in `tests/contracts/` must not use the runner to judge the runner's own behavior. Use explicit failure mechanisms, including when `zend.assertions=-1`; `tests/run.php` forwards that setting to every child harness. Component-level self-tests may use ordinary Kaly Tests definitions in `tests/unit/`, but they are always executed after the independent contracts and never replace false-green prevention coverage. A temporary probe is appropriate for investigations that do not warrant permanent regression coverage.

Commands:

```sh
php tests/run.php
php bin/kaly-tests --tests=tests/unit
php -d zend.assertions=-1 tests/run.php
php -d zend.assertions=-1 bin/kaly-tests --tests=tests/unit
php tests/postgres.php   # opt-in, needs KALY_TEST_POSTGRES_DSN
php vendor/bin/mago lint
php vendor/bin/mago analyze src
php vendor/bin/mago analyze
php bin/kaly-tests --tests=examples/resources
```

Run the contract suite and relevant checks before committing; run the complete fresh suite before integration. Do not use changed-only selection for this repository's own verification. Benchmark changes only when they address an actual performance hypothesis. Never claim that fewer selected tests, more assertions, or a green partial run proves correctness.

## 5. API and documentation

Read [docs/public-api.md](docs/public-api.md) before changing a public type. Internal implementation classes are marked `@internal`. Do not expand the public API to satisfy tests or internal implementation convenience. Keep exact signatures and configuration examples synchronized with the actual code. Executable examples should be verified; do not document hypothetical methods as available.

Update the relevant topical documentation and changelog when a public contract changes. Keep architecture rationale in [docs/design.md](docs/design.md) and empirical evidence separate from guarantees. Do not copy the numbered research reports into the product documentation.

## 6. Explicit non-goals

No PHPUnit compatibility layer, native mocking, coverage engine, automatic call-graph dependency analysis, project-wide mutation-testing campaigns or scores, distributed worker infrastructure, plugin architecture, editor or MCP integration, mandatory external analyzer or Doctrine-specific core. Targeted lexical mutation proof is a narrowly scoped operator challenge; do not expand it into a general mutation framework. Portable validation evidence, incremental validation and failure-history selection are removed non-goals; do not reintroduce validation memory without explicit maintainer direction. A new feature requires explicit maintainer approval and a demonstrated application need. Correctness fixes are not speculative scope expansion.

## 7. Delivery and reporting

Make small, reviewable commits. State what changed, why, commands run, results, skipped checks, remaining risks and any deviations from the validated spike. Do not claim that a test or release check passed if it was not executed. Never push, tag, publish, or change remote repository settings without explicit approval. Do not include application credentials, private fixtures, internal URLs, local paths or secrets in the product repository.
