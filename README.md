# Kaly Tests

**Dependency-driven testing for PHP.**

Compose the smallest useful environment, isolate mutable state, select tests for the changes in your workspace, and explore application behavior without turning every verification into a permanent test.

> **Pre-release starter:** this repository is being populated from a completed research spike. The runtime, CLI and contract tests have not yet been ported. The examples below describe the intended product, not a working installation of this starter. See [PORTING.md](PORTING.md).

## Why Kaly Tests?

The cost of a test is not just its assertions. It is also the environment it boots, the state it prepares, the dependencies it hides, and the maintenance it introduces.

Kaly Tests treats test definitions as PHP data and resource requirements as part of a test's signature. Expensive preparation can be shared within a worker while mutable scenario state remains isolated. A convention-based selector can choose candidate files before loading test definitions.

- **Compose:** use real components; replace external boundaries when necessary.
- **Isolate:** declare resources explicitly; share preparation, not mutable test state.
- **Select:** use workspace changes and project conventions to limit local feedback loops.
- **Explore:** use the same resource composition for temporary verification outside the runner.

## What it looks like

A plain test needs no application or database:

```php
return [
    test('VAT is included in the total', function () {
        expect(100 + 21)->toBe(121);
    }),
];
```

Resource types can express different isolation requirements:

```php
return [
    test('A repository saves an order', function (TransactionalDatabase $db) {
        // Exercise the real repository inside an isolated transaction.
    }),
    test('An outbox record is visible after commit', function (CommittedDatabase $db) {
        // Exercise a real commit and observe the resulting state.
    }),
];
```

These resource classes are application-owned examples, not built-in database adapters. The complete, executable versions and exact imports will be added during the port.

The intended local workflow:

```sh
vendor/bin/kaly-tests
vendor/bin/kaly-tests --changed
vendor/bin/kaly-tests --changed --plan
```

Run the full suite before integration. `--changed` is a conservative, convention-based aid, not a proof that unselected code is unaffected.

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

Kaly Tests is not a PHPUnit compatibility layer, a mocking framework, a coverage engine, a database framework or a static analyzer. The initial release is experimental. Parallel execution, success caching and finer-grained impact analysis are intentionally not part of the initial contract.

## Requirements

Target: PHP 8.3 or later, Composer, and Git for workspace selection. Kaly DI is used for the invocation contract. External services are needed only by resources that request them.

The package is not published yet. Installation and CLI examples will be verified against the ported package before release.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) and [AGENTS.md](AGENTS.md). The historical spike is maintained separately; this repository contains the product, not its entire research history.
