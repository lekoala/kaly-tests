# Getting started

Kaly Tests is a PHP library with a Composer binary, not a framework bootstrap.
A class-based file declares test
methods and a functional test file returns definitions; dependencies are
declared explicitly rather than prepared globally.

## Installation

Install the published package as a development dependency:

```sh
composer require --dev lekoala/kaly-tests
```

Use PHP 8.3 or later. Kaly Tests has no mandatory dependency beyond PHP
itself. Git is required for changed-file selection, not
for running the full suite. Resource-specific requirements belong to the
consuming application.

If your tests use application classes, make sure the project already autoloads
them (for example through an `App\` PSR-4 mapping) and run
`composer dump-autoload` after changing that mapping.

## Analyze tests with Mago

Add the package sources to `[source].includes` in `mago.toml` so Mago can
resolve the test functions and resource types. Keep any existing include entries.

```toml
[source]
includes = ["vendor/lekoala/kaly-tests/**/*.php"]
```

## First project

1. Create a `tests/` directory and a file ending in `Test.php`.
2. Declare an ordinary class whose `#[Test]` methods assert results using
   `expect()` — no inheritance required:

```php
<?php

declare(strict_types=1);

use Kaly\Tests\Test;

use function Kaly\Tests\expect;

final class ExampleTest
{
    #[Test]
    public function vatIsIncludedInTheTotal(): void
    {
        expect(100 + 21)->toBe(121);
    }
}
```

3. Run the binary from the project root:

```sh
php vendor/bin/kaly-tests
```

The explicit PHP invocation is portable, particularly useful on Windows where
a shell proxy is inconvenient.

```text
ExampleTest
✓ PASSED  vatIsIncludedInTheTotal

Tests: 1, passed: 1, failed: 0, errors: 0, skipped: 0, risky: 0, assertions: 1, time: 2.4 ms
Phases: selection 0.0 ms, discovery 1.1 ms, planning 1.2 ms, execution 2.4 ms (acquisition 0.0 ms, test 1.5 ms, cleanup 0.0 ms)
```

Timings vary; the line format is stable enough for humans, not a machine
contract. Class-based cases are grouped under their class name; when a method
follows the camel-case `test*` convention, that prefix is hidden in this
display only. Fast cases like this one do not appear in `Slowest cases`
because the default performance threshold is 100 ms.

The default test directory is `tests`. The runner discovers class-based files
ending in `*Test.php` and functional files ending in `.test.php`, recursively,
in sorted order.

## Choose the declaration style

The class form is the reference form for durable suites: the test carries a
native PHP identity, stable across file moves and visible to IDE navigation,
refactoring and external analysis. Extending `TestCase` is optional — it
enables the `test*` method convention so methods need no attribute:

```php
use Kaly\Tests\Dataset;
use Kaly\Tests\Test;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class IntervalTest extends TestCase
{
    #[Test('12:30 lunch')]
    #[Dataset(['lunch' => [12, 30]])]
    public function lunch(int $hour, int $minute): void
    {
        expect(DateTimeImmutable::createFromFormat('H:i', sprintf('%02d:%02d', $hour, $minute))->format('H:i'))
            ->toBe('12:30');
    }
}
```

For small, self-contained scenarios and rapid exploration, a `.test.php` file
can instead return closure-based definitions:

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

A functional file may return one `TestDefinition` or a list of them; its test
identity is the file plus the label, because a closure is anonymous. Both
forms share resource injection, datasets, assertions, selection and
reporting.

The object form is a declaration style, not a PHPUnit compatibility layer.
There is no assertion API on `TestCase`, no `setUp()` or `tearDown()`, no
constructor injection and no container access. Keep dependencies on the test
method signature. PHPUnit also uses the `*Test.php` convention, so keep the
two runners' inventories in separate directories or pass an explicit
`--tests=DIR` scope during progressive adoption. Read
[Writing tests](writing-tests.md#choosing-a-declaration-form) for the
recommendation table, identity, inheritance and isolation rules.

## Resource definitions

A test that declares a typed parameter receives a resource. Resources are
declared once in `tests/resources.php` (or another file passed with
`--resources=FILE`):

```php
<?php

declare(strict_types=1);

use App\FrozenClock;
use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create()
    ->factory(FrozenClock::class, static fn (): FrozenClock => new FrozenClock());
```

`src/FrozenClock.php` is an application class under the `App\` namespace mapped
to `src/`. The test file is complete:

```php
<?php

declare(strict_types=1);

use App\FrozenClock;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('Frozen clock returns the fixed timestamp', function (FrozenClock $clock): void {
        expect($clock->now())->toBe('2026-01-01 12:00:00');
    }),
];
```

The default file is optional; a suite without resources needs no
`tests/resources.php`. See [Resources and isolation](resources.md).

## Selection configuration

`--changed` reads `tests/selection.php` (or `--selection=FILE`). The
`tests()` directories declared there are the default inventory in every mode.
An explicit `--tests=DIR` restricts the inventory for that invocation, in full
runs as well as `--changed`; a nested path inherits the nearest selection and
resource files. Without a selection file, the built-in `tests` root applies; a
custom root must declare itself in `selection.php`. See
[Workspace selection](selection.md).

## Commands and exit codes

```sh
php vendor/bin/kaly-tests                  # full suite
php vendor/bin/kaly-tests plan             # plan without executing
php vendor/bin/kaly-tests --changed        # working-tree selection
php vendor/bin/kaly-tests --changed=main   # also include committed branch changes
php vendor/bin/kaly-tests catalog          # inspect lightweight specification implementations
php vendor/bin/kaly-tests --help
```

| Exit code | Meaning |
| --- | --- |
| `0` | Success, help, a plan without planning errors, or an empty selection explained by `emptyReason` |
| `1` | Test failures/errors, an incomplete run, `no_tests_found`, a risky test, or planning errors in a `plan` inspection |
| `2` | Invalid invocation, invalid configuration, discovery failure, missing Git repository for `--changed` |

`--bootstrap=FILE` is an optional escape hatch for loading a project bootstrap.
Its path is resolved relative to the current working directory unless it is
absolute. It runs after argument validation and the package autoloader, and
before the resource and selection definitions and test discovery. `--help` does
not load it. A normal Composer installation does not need it. A bootstrap that
throws is a configuration error: the CLI reports it and exits with `2`.

Add the local operational artifact directory to your project's `.gitignore` when
you write reports or use mutation proofs:

```gitignore
/.kaly-tests/
```

The selector ignores `.kaly-tests/` even when it is not ignored by Git, so
runner artifacts cannot turn the next `--changed` run into a full run.

When important behavior deserves a lightweight specification, `tests/catalog.md`
can connect stable scenario identifiers to ordinary PHP definitions and expose
missing implementations. Catalog inspection is optional and does not execute
tests. See [Test catalogs](catalog.md).

## Project verification recipes

The runner does not orchestrate the whole project pipeline. Direct invocation
is the canonical execution path, and no task runner is required. Keep the
project's verification recipes runner-agnostic: repository documentation, a
project task runner, existing Composer scripts and CI YAML are all valid places
to expose the same underlying commands.

Names such as `test-contracts`, `test-unit`, `test-no-assertions`, `lint`,
`analyze` and `check` are useful only as semantic compositions of those
commands. They are not mandatory target names, and a runner recipe should not
hide the underlying command line or its arguments.

A local feedback loop can combine full-scope static analysis with a focused
runner invocation:

```sh
php vendor/bin/mago analyze
php vendor/bin/kaly-tests --changed
```

The full fresh validation recipe remains the integration and release safety
net:

```sh
php vendor/bin/mago analyze
php vendor/bin/kaly-tests --workers=4
```

Adapt tool names and worker counts to the project. If the project wraps these
commands in a task interface, that interface should forward runner arguments
transparently rather than hiding them. Existing Composer scripts keep working,
but they are no longer the recommended orchestration layer. Static analysis
retains its normal full project scope. Full validation must cover every
required composition, not merely one default invocation. See
[Using Kaly Tests as a coding agent](agent-guide.md).

The complete option and report reference is in
[Public API and compatibility](public-api.md).
