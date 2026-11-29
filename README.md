# Kaly Tests

**Dependency-driven testing for PHP.**

Compose the smallest useful environment, isolate mutable state, select tests for
the changes in your workspace, and explore application behavior without turning
every verification into a permanent test.

Kaly Tests is experimental (`0.x`). The public surface described in
[Public API and compatibility](docs/public-api.md) is the only compatibility
promise, and it may still change between minor releases.

## Why Kaly Tests?

The cost of a test is not just its assertions. It is also the environment it
boots, the state it prepares, the dependencies it hides, and the maintenance it
introduces.

Kaly Tests treats test definitions as PHP data and resource requirements as
part of a test's signature. Expensive preparation can be shared within a worker
while mutable scenario state remains isolated. A convention-based selector can
choose candidate files before loading test definitions.

- **Compose:** use real components; replace external boundaries when necessary.
- **Isolate:** declare resources explicitly; share preparation, not mutable
  test state.
- **Select:** use workspace changes and project conventions to limit local
  feedback loops.
- **Explore:** use the same resource composition for temporary verification
  outside the runner.

## What it looks like

A plain test needs no application or database. A test file returns definitions:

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

Resource types express isolation requirements. They are application-owned PHP
composition, not built-in adapters. A complete example starts with an
application component, `src/FrozenClock.php`:

```php
<?php

declare(strict_types=1);

namespace App;

final class FrozenClock
{
    public function now(): string
    {
        return '2026-01-01 12:00:00';
    }
}
```

Declare its factory in `tests/resources.php`:

```php
<?php

declare(strict_types=1);

use App\FrozenClock;
use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create()
    ->factory(FrozenClock::class, static fn (): FrozenClock => new FrozenClock());
```

Then request it by type and assert the observable result in
`tests/Invoice.test.php`:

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

Map `App\` to `src/` under `autoload.psr-4` in the application's `composer.json`
(see [Getting started](docs/getting-started.md)); run `composer dump-autoload` if
you add the mapping after installing. The test file only declares definitions.

The local workflow:

```sh
vendor/bin/kaly-tests
vendor/bin/kaly-tests --changed
vendor/bin/kaly-tests --changed --plan
```

Run the full suite before integration. `--changed` is a conservative,
convention-based aid, not a proof that unselected code is unaffected.

## Documentation

- [Getting started](docs/getting-started.md)
- [Writing tests](docs/writing-tests.md)
- [Resources and isolation](docs/resources.md)
- [Workspace selection](docs/selection.md)
- [Exploration with Runtime](docs/exploration.md)
- [Public API and compatibility](docs/public-api.md)
- [Guide for application agents](docs/agent-guide.md)
- [Design and boundaries](docs/design.md)

## Scope

Kaly Tests is not a PHPUnit compatibility layer, a mocking framework, a
coverage engine, a database framework or a static analyzer. The initial release
is experimental. Parallel execution, success caching and finer-grained impact
analysis are intentionally not part of the initial contract.

## Requirements

PHP 8.3 or later, Composer, and Git for workspace selection. Kaly DI is used for
the invocation contract. External services are needed only by resources that
request them.

The package has not been published on Packagist yet. Until the first release,
install it from a checkout through a Composer path repository. The installation
command and examples are verified against a clean consumer before tagging. See
[Getting started](docs/getting-started.md).

## Examples

The [`examples/`](examples/README.md) directory contains runnable examples for a
development checkout. Its support classes are loaded through `autoload-dev`, so
they are not executable from an installed dependency.

## Contributing

Development notes are kept in `CONTRIBUTING.md` and `AGENTS.md` in the
development repository. The historical spike lives in a separate repository;
this repository contains the product, not its entire research history.
[docs/design.md](docs/design.md) records the exact source commit and the
evidence carried over from it.
