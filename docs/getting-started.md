# Getting started

Kaly Tests is a PHP library with a Composer binary, not a framework bootstrap.
A test file returns definitions; dependencies are declared explicitly rather
than prepared globally.

## Installation

The package is published as GitHub tags; Packagist is not configured yet.
Install a tagged release through a Composer VCS repository:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/lekoala/kaly-tests"
        }
    ],
    "require-dev": {
        "lekoala/kaly-tests": "^0.6"
    },
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
```

Then run `composer update`. A fresh project has no lock file, so Composer
refuses a partial `composer update lekoala/kaly-tests`; the full command
resolves the repository dependency and writes the lock file. If you add the
`App\\` mapping to an existing project, run `composer dump-autoload` so the
test classes can be resolved. For a development checkout instead of a tag, use
a Composer `path` repository and `lekoala/kaly-tests: "@dev"`.

Use PHP 8.3 or later. Git is required for changed-file selection, not for
running the full suite. Resource-specific requirements belong to the consuming
application.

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

## Commands and exit codes

```sh
vendor/bin/kaly-tests                  # full suite
vendor/bin/kaly-tests --plan           # plan without executing
vendor/bin/kaly-tests --changed        # selection from the workspace
vendor/bin/kaly-tests --changed=main   # changes since the merge base with main
vendor/bin/kaly-tests --reuse-from=main   # verify portable validation evidence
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
release safety net. Evidence reuse policies belong in explicit project recipes.
See [Using Kaly Tests as a coding agent](agent-guide.md).

The complete option and report reference is in
[Public API and compatibility](public-api.md).
