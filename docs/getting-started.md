# Getting started

Kaly Tests is a PHP library with a Composer binary, not a framework bootstrap.
A test file returns definitions; dependencies are declared explicitly rather
than prepared globally.

## Installation

Install the published package as a development dependency:

```sh
composer require --dev lekoala/kaly-tests
```

Use PHP 8.3 or later. Kaly Tests requires Kaly DI 0.6.x; Composer resolves
that dependency automatically. Git is required for changed-file selection, not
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

1. Create a `tests/` directory and a file ending in `.test.php`.
2. Return test definitions using `test()` and assert a result using `expect()`.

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

3. Run the binary from the project root:

```sh
vendor/bin/kaly-tests
```

```text
PASSED  tests/Example.test.php::VAT is included in the total

Slowest cases:
  2.4 ms tests/Example.test.php::VAT is included in the total (acquisition 0.0 ms, test 1.5 ms, cleanup 0.0 ms)

Tests: 1, passed: 1, failed: 0, errors: 0, skipped: 0, risky: 0, assertions: 1, time: 2.4 ms
Phases: selection 0.0 ms, discovery 1.1 ms, planning 1.2 ms, execution 2.4 ms (acquisition 0.0 ms, test 1.5 ms, cleanup 0.0 ms)
```

Timings vary; the line format is stable enough for humans, not a machine
contract.

The default test directory is `tests`. The runner discovers files ending in
`.test.php`, recursively, in sorted order. A file may return one
`TestDefinition` or a list of them.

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

## Project preferences

Create `tests/config.php` at the project root to turn off failure history by default.

```php
<?php

declare(strict_types=1);

return ['failedHistory' => false];
```

Failure history is enabled when the file or key is absent. Use
`--failed-history` to enable it for one run or `--failed-history=FILE` to
enable it with a custom store. `--no-failed-history` disables it for that run.
The same project preferences apply when targeting a test subdirectory.
Selection and execution modes such as `--changed` and `--incremental` are
chosen at invocation time.

## Commands and exit codes

```sh
vendor/bin/kaly-tests                  # full suite
vendor/bin/kaly-tests --plan           # plan without executing
vendor/bin/kaly-tests --changed        # working-tree selection
vendor/bin/kaly-tests --changed=main   # also include committed branch changes
vendor/bin/kaly-tests --incremental      # experimentally reuse local file-level validation
vendor/bin/kaly-tests --catalog-check     # inspect lightweight specification implementations
vendor/bin/kaly-tests --help
```

| Exit code | Meaning |
| --- | --- |
| `0` | Success, help, a plan without planning errors, or an empty selection explained by `emptyReason` |
| `1` | Test failures/errors, an incomplete run, `no_tests_found`, a risky test without `--allow-risky`, or planning errors in `--plan` |
| `2` | Invalid invocation, invalid configuration, discovery failure, missing Git repository for `--changed` |

`--bootstrap=FILE` is an optional escape hatch for loading a project bootstrap.
Its path is resolved relative to the current working directory unless it is
absolute. It runs after argument validation and the package autoloader, and
before the resource and selection definitions and test discovery. `--help` does
not load it. A normal Composer installation does not need it. A bootstrap that
throws is a configuration error: the CLI reports it and exits with `2`.

Add the local history directory to your project's `.gitignore`:

```gitignore
/.kaly-tests/
```

The selector ignores `.kaly-tests/` even when it is not ignored by Git, so an
untracked history file cannot turn the next `--changed` run into a full run.
`--plan` reads the failure history but never rewrites it.

When important behavior deserves a lightweight specification, `tests/catalog.md`
can connect stable scenario identifiers to ordinary PHP definitions and expose
missing implementations. Catalog inspection is optional and does not execute
tests. See [Test catalogs](catalog.md).

## Project verification recipes

The runner does not orchestrate the whole project pipeline. Keep verification
recipes in the application, for example:

```json
{
    "scripts": {
        "verify": [
            "mago analyze",
            "kaly-tests --changed"
        ],
        "verify:full": [
            "mago analyze",
            "kaly-tests --workers=4"
        ]
    }
}
```

Static analysis retains its normal full project scope. `verify` is a local
feedback loop; the full fresh validation recipe remains the integration and
release safety net. It must cover every required composition, not merely one
default invocation. Incremental validation, when desired, is an explicit opt-in
development recipe rather than an implicit default. See
[Using Kaly Tests as a coding agent](agent-guide.md).

The complete option and report reference is in
[Public API and compatibility](public-api.md).
