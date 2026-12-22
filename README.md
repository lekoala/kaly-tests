# Kaly Tests

[![Packagist Version](https://img.shields.io/packagist/v/lekoala/kaly-tests)](https://packagist.org/packages/lekoala/kaly-tests)
[![PHP Version](https://img.shields.io/packagist/php-v/lekoala/kaly-tests)](https://packagist.org/packages/lekoala/kaly-tests)
[![CI](https://github.com/lekoala/kaly-tests/actions/workflows/ci.yml/badge.svg)](https://github.com/lekoala/kaly-tests/actions/workflows/ci.yml)
[![License](https://img.shields.io/github/license/lekoala/kaly-tests)](LICENSE)

**Dependency-driven testing for PHP.**

Kaly Tests helps you validate real application behavior without booting more of
your application than a test needs. Test files are plain PHP definitions;
their typed parameters declare the resources they use. The runner plans those
dependencies before execution, isolates mutable state, supports focused local
validation, and reuses the same composition for exploration outside the
runner. It has zero mandatory dependencies beyond PHP itself.

The Kaly application framework is not required. Kaly Tests works with ordinary
PHP applications and can be adopted progressively next to an existing runner.

Kaly Tests is experimental (`0.x`). The compatibility boundary is documented in
[Public API and compatibility](docs/public-api.md).

## Principles

- **Compose** real components and replace only external boundaries that are
  irrelevant, unsafe or unavailable.
- **Isolate** mutable scenario state while sharing preparation that is safe to
  reuse.
- **Select** a focused validation for local feedback, then keep a full fresh
  run as the integration and release safety net.
- **Explore** real behavior with the same resource composition without turning
  every probe into a permanent test.

## Install and run a first test

```sh
composer require --dev lekoala/kaly-tests
```

Create `tests/ExampleTest.php`:

```php
<?php

declare(strict_types=1);

use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class ExampleTest extends TestCase
{
    public function testVatIsIncludedInTheTotal(): void
    {
        expect(100 + 21)->toBe(121);
    }

    public function testZeroRatedItemsKeepTheirPrice(): void
    {
        expect(100 + 0)->toBe(100);
    }
}
```

Run it from the project root:

```sh
php vendor/bin/kaly-tests
```

```text
ExampleTest
✓ PASSED  VatIsIncludedInTheTotal
✓ PASSED  ZeroRatedItemsKeepTheirPrice

Tests: 2, passed: 2, failed: 0, errors: 0, skipped: 0, risky: 0, assertions: 2, time: 1.7 ms
Phases: selection 0.0 ms, discovery 0.5 ms, planning 0.5 ms, execution 1.9 ms (acquisition 0.0 ms, test 0.8 ms, cleanup 0.0 ms)
```

The class form is the reference form for durable suites: the test carries a
native PHP identity (`ExampleTest::testVatIsIncludedInTheTotal`), stable across
file moves and visible to IDE navigation, refactoring and external analysis.
The final report groups cases from one class under a single heading and hides
the conventional camel-case `test` prefix, while exact identities remain
unchanged for targeting and machine-readable reports. The planner sees the
original method signature, so typed resources are injected per method, and a
fresh instance is created for every case. There is no PHPUnit compatibility
layer, constructor injection, setup hook or assertion API on `TestCase` —
which is itself optional: a plain class whose methods carry `#[Test]` works
without any inheritance. See
[Class-based definitions](docs/writing-tests.md#class-based-definitions).

## Use the functional form for small explorations

A `.test.php` file can instead return definitions built from closures. This
form suits small, self-contained scenarios and rapid exploration — its
identity is the file plus the label, because a closure is anonymous:

```php
<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('VAT is included in the total', function (): void {
        expect(100 + 21)->toBe(121);
    }),
];
```

Both declaration styles use the same execution engine, datasets, resources and
reports. See
[Choosing a declaration form](docs/writing-tests.md#choosing-a-declaration-form)
for the recommendation table.

## Compose typed resources

A test does not build its environment inside the test body. It declares the
typed resources it needs:

```php
use App\Invitations\InvitationService;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class InvitationTest extends TestCase
{
    public function testAnExpiredInvitationCannotBeAccepted(InvitationService $invitations): void
    {
        $invitation = $invitations->create(
            'ada@example.com',
            expiresAt: new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        );

        expect($invitations->accept($invitation->id))->toBeFalse();
    }
}
```

The application owns the composition in `tests/resources.php`:

```php
use App\Invitations\Clock;
use App\Invitations\FixedClock;
use App\Invitations\InvitationRepository;
use App\Invitations\InvitationService;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;

return ResourceDefinitions::create()
    ->factory(
        Clock::class,
        static fn (): Clock => new FixedClock(new DateTimeImmutable('2026-01-02T12:00:00+00:00')),
        scope: Scope::Worker,
    )
    ->factory(
        InvitationRepository::class,
        static fn (): InvitationRepository => new InvitationRepository(),
    )
    ->factory(
        InvitationService::class,
        static fn (InvitationRepository $repository, Clock $clock): InvitationService => new InvitationService(
            $repository,
            $clock,
        ),
    );
```

`Scope::Worker` is for immutable or safely reusable preparation within one
worker. `Scope::Test` is the default and gives each case fresh mutable state.
The complete runnable version of this example is in
[`examples/invitations`](examples/invitations); it requires a development
checkout because example support classes use `autoload-dev`.

## Validate and observe

```sh
php vendor/bin/kaly-tests                         # full validation
php vendor/bin/kaly-tests --workers=4             # persistent parallel workers
php vendor/bin/kaly-tests plan --changed          # inspect working-tree selection
php vendor/bin/kaly-tests --changed               # validate working-tree changes
php vendor/bin/kaly-tests --changed=origin/main   # include committed branch changes
php vendor/bin/kaly-tests tests/Service.test.php:42
php vendor/bin/kaly-tests --id='App\Tests\ServiceTest::testExpiry'
php vendor/bin/kaly-tests --id='tests/Service.test.php::rejects expiry'
php vendor/bin/kaly-tests --events=events.ndjson --progress
php vendor/bin/kaly-tests --slowest=10            # expand the performance summary
php vendor/bin/kaly-tests --slowest-ms=0          # include every measured performance row
```

`--changed` is conservative local feedback, not a release proof. Parallel
execution keeps Test resources per case and Worker resources per worker
process. Structured events are incremental NDJSON for tooling; `--progress` is
human-readable stderr output. The final text report uses visual status prefixes
(with color when stdout is a terminal) and lists slow cases or costly resources
only when they take at least 100 ms by default. `--slowest-ms=N` changes that
threshold, `--slowest-ms=0` shows every measured row and `--slowest=0` disables
those sections.

Direct invocation is the canonical execution path. On Windows, or wherever a
shell proxy is inconvenient, invoke the PHP entrypoint explicitly:

```sh
php vendor/bin/kaly-tests
php vendor/bin/kaly-tests --changed
```

Composer scripts remain supported in consuming projects, but they are no longer
the recommended task interface. Composer may also run the PHP child process
through a pipe on Windows, which hides the terminal from automatic color
detection. If a project keeps a Composer script whose output is displayed in a
terminal, set `FORCE_COLOR=1`:

```json
"scripts": {
    "tests": [
        "@putenv FORCE_COLOR=1",
        "@php vendor/bin/kaly-tests"
    ]
}
```

`NO_COLOR` keeps precedence and disables colors even when `FORCE_COLOR` is set.

## Test server-rendered web behavior without a browser

Optional PSR-15 web resources can navigate documents, follow links, submit the actual rendered form and preserve cookies in the same PHP process. Redirects remain explicit, responses stay PSR-7 for `expectResponse()`, and unsupported form behavior fails rather than being approximated:

```php
$web->visit('/checkout')
    ->form('checkout')
    ->submit(['email' => 'ada@example.test']);

expectResponse($web->response())->toHaveStatus(303);
```

Use this for server-rendered documents, forms, authentication and navigation; use a real browser when JavaScript, rendering or layout matters. See [Semantic web testing](docs/web-testing.md).

## Torture a regression test with targeted mutations

When a boundary or regression test matters, ask whether it would notice small
operator changes in the implementation line it protects:

```sh
php vendor/bin/kaly-tests mutate src/Price.php:42 tests/Price.test.php
```

Kaly Tests generates independent lexical mutations with PHP's native tokenizer,
runs the selected tests once per mutation in isolated processes, restores the
source byte for byte and reports each mutation as `DETECTED`, `UNDETECTED` or
`INVALID`. For strict regression validation, add `--require-detected` so any
surviving mutation fails the command:

```sh
php vendor/bin/kaly-tests mutate src/Price.php:42 tests/Price.test.php --require-detected
```

This is targeted evidence, not a project-wide mutation score. See
[Targeted mutation proof](docs/mutation-proof.md).

## Lightweight specifications, when useful

Not every test needs a specification. Keep ordinary technical regressions in
PHP. For important application behavior, an optional Markdown catalog can own a
stable scenario reference and canonical title:

```markdown
# Test catalog

## Identifier conventions

| Prefix | Family | Responsibility |
| --- | --- | --- |
| Q | Queries | Search, filtering and pagination |

## Query behavior

### Q04 — HTML and JSON equivalence

Both endpoints return the same rows,
ordering and totals for the same query.
```

This is a complete minimal catalog document. The PHP below is the corresponding
implementation excerpt.

Implement the scenario with an ordinary definition:

```php
test('Q04', function (DemoApp $demo): void {
    // Verify the expected behavior.
});
```

Inspect implementation completeness:

```sh
php vendor/bin/kaly-tests catalog
```

```text
MISSING U02 — Enhanced interaction
```

The catalog owns the expected behavior; PHP owns its executable verification.
Missing implementations are derived automatically, ordinary uncataloged tests
remain valid, and implementation completeness is not a guarantee of behavioral
correctness. `examples/catalog` is a tiny runnable project showing an implemented
scenario, an intentionally missing scenario, an ordinary uncataloged test,
canonical title reporting, report-only inspection and strict completeness. See
[Test catalogs](docs/catalog.md).

## Explore without a permanent test

`Runtime` uses the same resource composition for a temporary probe:

```php
use App\Invitations\InvitationService;
use Kaly\Tests\Runtime;

$resources = require __DIR__ . '/tests/resources.php';
$runtime = new Runtime($resources);

$result = $runtime->invoke(static function (InvitationService $invitations): array {
    return $invitations->findExpired();
});
```

Use this to reproduce or inspect behavior. When a probe reveals a defect worth
protecting, add the smallest durable regression test in the runner that owns
your permanent suite.

## Progressive adoption

Kaly Tests can run next to PHPUnit, Pest or another existing runner. Start by
reusing application factories in a resource composition, use `Runtime` for
investigations, and add focused Kaly definitions where dependency isolation is
most valuable. There is no requirement to migrate an existing suite all at
once. Because PHPUnit and Kaly class-based tests both use the `*Test.php`
convention, keep their inventories in separate directories or pass an explicit
`--tests=DIR` scope while the two runners coexist.

If the project uses Mago, add the Kaly Tests source files to its analysis
includes when introducing the first tests. See [Analyze tests with Mago](docs/getting-started.md#analyze-tests-with-mago).

## Documentation

- [Getting started](docs/getting-started.md) — installation and first project setup
- [Writing tests](docs/writing-tests.md) — definitions, datasets, assertions and failures
- [Resources and isolation](docs/resources.md) — composition, scopes and cleanup
- [Workspace selection](docs/selection.md) — changed-file selection, planning and targeting
- [Exploration](docs/exploration.md) — temporary verification with `Runtime`
- [Test catalogs](docs/catalog.md) — optional lightweight specifications and implementation completeness
- [Targeted mutation proof](docs/mutation-proof.md) — operator challenges for focused tests
- [PSR-7 assertions](docs/http-assertions.md) — optional response expectations
- [Semantic web testing](docs/web-testing.md) — in-process documents, forms and navigation
- [Public API](docs/public-api.md) — exact compatibility surface
- [Upgrade guide](UPGRADE.md) — breaking-change migration notes
- [Agent guide](docs/agent-guide.md) — validation policy for coding agents
- [Design](docs/design.md) — architecture and explicit boundaries

## Requirements

PHP 8.3 or later and Composer — Kaly Tests has no mandatory dependency beyond
PHP itself. Git is needed when using changed-file selection. External services
are required only by the resources your project declares, and the optional
semantic web client keeps its PSR and Symfony dependencies explicit suggestions.

## Agent skill for applications

Kaly Tests ships the [`kaly-tests` skill](skills/kaly-tests/SKILL.md) in
`vendor/lekoala/kaly-tests/skills/kaly-tests/`. It guides agents working on tests
and resource composition in PHP applications that use the package.

To make the skill available to Codex, copy the folder from the application root
on macOS or Linux:

```sh
mkdir -p .agents/skills
cp -R vendor/lekoala/kaly-tests/skills/kaly-tests .agents/skills/
```

In PowerShell, run:

```powershell
New-Item -ItemType Directory -Force .agents/skills | Out-Null
Copy-Item -Recurse vendor/lekoala/kaly-tests/skills/kaly-tests .agents/skills/
```

Invoke `$kaly-tests` in Codex or let Codex select it for relevant tasks. For
another agent, use its configured project skills directory. Review the copied
skill when you upgrade Kaly Tests and
[adapt it to your project](skills/kaly-tests/README.md).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for development setup, maintainer
verification records and the release process. Bug reports and focused pull
requests are welcome; new public API surface requires a demonstrated use case.
