# Public API and compatibility

Kaly Tests is experimental (`0.x`). Keep the public surface deliberately small.
Everything not listed here is an implementation detail, even when PHP
visibility must be `public`; implementation classes carry an `@internal` marker.

## Functions

```php
namespace Kaly\Tests;

function test(string $name, Closure $callback): TestDefinition;
function expect(mixed $actual, string $context = ''): Expectation;
function skip(string $reason): never;
```

`src/functions.php` is loaded through Composer `autoload.files`.

## Types

| Contract | Namespace | Signature |
| --- | --- | --- |
| `TestDefinition` | `Kaly\Tests\Definition` | `with(array ...$rows): self`, `withNamed(string $name, array $arguments = []): self`, `withDataset(iterable $cases): self`, `skip(string $reason): self` |
| `Expectation` | `Kaly\Tests\Assertion` | `toBe`, `notToBe`, `toEqual`, `notToEqual`, `toBeTrue`, `toBeFalse`, `toBeNull`, `notToBeNull`, `toBeInstanceOf(string $class)`, `toBeEmpty()`, `notToBeEmpty()`, `toHaveCount(int $expected)`, `toContain(mixed $needle)`, `notToContain(mixed $needle)`, `toHaveKey(int\|string $key)`, `notToHaveKey(int\|string $key)`, `toMatch(string $pattern)`, `toStartWith(string $prefix)`, `toEndWith(string $suffix)`, `toBeGreaterThan`, `toBeGreaterThanOrEqual`, `toBeLessThan`, `toBeLessThanOrEqual` (`int\|float`), `toBeString`, `toBeInt`, `toBeFloat`, `toBeArray`, `toBeBool`, `toBeFile`, `toBeDirectory`, `toThrow(string $expectedClass, ?string $messageContains = null)` |
| `ResourceDefinitions` | `Kaly\Tests\Resource` | `create(): self`, `factory(string $id, Closure $factory, ?Closure $release = null, Scope $scope = Scope::Test): self`, `tag(string $id, string ...$tags): self` |
| `Scope` | `Kaly\Tests\Resource` | Enum cases `Test` (`test`) and `Worker` (`worker`) |
| `Runtime` | `Kaly\Tests` | `__construct(ResourceDefinitions $resources)`, `invoke(Closure $callback): mixed` |
| `SelectionConfig` | `Kaly\Tests\Selection` | `create(): self`, `tests(string ...$directories): self`, `map(string $source, string $target): self`, `invalidateOn(string ...$paths): self`, `module(string $module, string ...$dependsOn): self` |

`TestDefinition` is returned by a test file. `Expectation` accepts the exact
method list above; there is no `__call()` and no generated assertion. `map()`
takes directories or exact files on both sides, matched on a path boundary.

`skip()` is only meaningful in the body of a scenario: it runs the normal
cleanup and produces a `skipped` case. A resource factory that calls it is an
error, and a cleanup failure takes precedence over the skip.

The assertion message is human text and may change between versions. The
machine-readable parts are the case status, the context, and the caller file and
line reported as `location` in the JSON report.

`Runtime::invoke()` rethrows the callable or acquisition exception unchanged
when cleanup succeeds. When cleanup also fails, it throws a `ResourceException`
whose message starts with the primary error and lists every cleanup failure;
the primary error is available as `getPrevious()`.

An invalid callback signature is also reported as a `ResourceException`. This
keeps the internal planning error out of the public contract while preserving
its message.

## Documented exceptions

| Exception | Namespace | Meaning |
| --- | --- | --- |
| `AssertionFailure` | `Kaly\Tests\Assertion` | An assertion failed; extends `RuntimeException` |
| `ResourceException` | `Kaly\Tests\Resource` | Resource definition, acquisition or cleanup failure, or an invalid `Runtime` signature |
| `SelectionError` | `Kaly\Tests\Selection` | Invalid selection configuration or Git context |

`DiscoveryError`, `PlanningError` and `PlanningResult` are internal. Discovery
failures reach the CLI with exit `2`, except an inventory without any test file,
which is reported as `no_tests_found` with exit `1`. Planning failures are
reported per test with exit `1`. Callers that use those internals directly are
relying on an internal contract.

## CLI

Binary: `vendor/bin/kaly-tests`, package source `bin/kaly-tests`.

| Option | Default | Meaning |
| --- | --- | --- |
| `--tests=DIR` | from `SelectionConfig::tests()`, else `tests` | Restrict the inventory to this directory; maps and modules still come from the selection file |
| `--resources=FILE` | `<tests>/resources.php` | Resource definitions |
| `--selection=FILE` | `<tests>/selection.php` | Selection configuration |
| `--changed[=REF]` | off | Select from working-tree changes, optionally since a Git reference |
| `--failed-history=FILE` | per resolved resources file: `.kaly-tests/failed.json` for `tests/resources.php`, `.kaly-tests/compositions/<path>.json` otherwise | Failure history store |
| `--no-failed-history` | off | Do not read or write failure history |
| `--filter=REGEX` | none | Keep cases whose id matches; a bare value is a literal substring |
| `--without=TAG[,TAG]` | none | Skip plans using any listed resource tag; repeatable, values accumulate |
| `--requires=TAG[,TAG]` | none | Keep only plans using all listed tags; repeatable, values accumulate |
| `--plan` | off | Print the plan without executing or writing failure history |
| `--json=FILE` | none | Write a JSON report |
| `--allow-risky` | off | Accept cases that executed no assertion |
| `--bootstrap=FILE` | none | Load a project bootstrap after the package autoloader and before discovery |
| `--help`, `-h` | | Print usage |

Exit codes: `0` success, help, or an empty selection explained by a reason;
`1` test failures, an incomplete run, `no_tests_found`, risky tests without
`--allow-risky`, or planning errors; `2` invalid invocation, configuration,
discovery or Git context.

By default, a full run discovers every directory declared by
`SelectionConfig::tests()`. When no selection file exists, that is `tests`. An
explicit `--tests=DIR` restricts the inventory for the current invocation in
every mode. A nested path inherits the nearest `selection.php` and
`resources.php`, so module conventions keep working. Without a selection file,
the built-in `tests` root is used; declare a custom root in `selection.php`.

The CLI writes the final report, the plan and an empty-selection outcome to
stdout. Selection diagnostics, warnings, history pruning and configuration
errors go to stderr. No diagnostic is printed to stdout before the tests run.

`--bootstrap` is optional. Its path is resolved relative to the current working
directory unless absolute. The CLI loads it after argument validation and
before the resource and selection definitions, so a project autoloader is
available to both. It does not replace the Composer autoloader. A normal
Composer installation does not need it. `--help` is answered before the
bootstrap. A bootstrap that throws is reported as a configuration error and
exits with `2`. A changed bootstrap inside the workspace invalidates
`--changed`.

## JSON report

`--json=FILE` writes a document with `schemaVersion: 1`, `totals`, `phases`,
`planningErrors`, `runtimeErrors`, `missing`, `emptyReason`, `scope`,
`workerResources`, `selection` (or `null` without `--changed`) and `tests`.
`totals.expected` counts the planned cases and `missing` lists the planned ids
that produced no terminal result; the text report prints a `MISSING` line for
each one and the run exits with `1`.

`emptyReason` is `no_workspace_changes`, `no_relevant_changes`,
`excluded_by_filters` or `no_tests_found`, or `null` for a non-empty run.
`scope` reports `selection` (`full` or `changed`), `inventoryRestricted` and
`filtered`, so an agent can tell a full run from a selected or filtered one. Each test exposes `id`, `status`, `message`,
`assertions`, `durationMs`, `acquisitionMs`, `testMs`, `cleanupMs` and
`resources`. This schema is an experimental output for tooling, not a frozen
format; changes are recorded in the changelog.

## Compatibility

- Minimum PHP: 8.3.
- Kaly DI: `^0.4 || ^0.6` is declared because a supported Kaly application still
  uses 0.4. Both series are verified by the contract suite, not merely by
  callable signatures. The engine uses only `Kaly\Di\Injector`.
- The runner is sequential and single-worker. Parallelism, success caching,
  coverage, native mocking, PHPUnit compatibility and a plugin system are not
  part of 0.1.
- Internals are not public contracts: discovery, planner, container, runner,
  selectors, Git changes, failure history, reporters, `Assertions`, `Export`
  and the CLI application are all `@internal`.

During `0.x`, breaking changes are possible. Record them explicitly in the
changelog and keep migration guidance proportional. Do not claim 1.0-style
stability before it is agreed.
