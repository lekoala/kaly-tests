# Writing tests

A regression test protects a behavior that matters. Prefer testing an
observable result through a real component rather than asserting private
implementation details or arbitrary call sequences.

## Terminology

A **definition** is the declarative `TestDefinition` returned by a test file. A
**case** is one executable invocation of that definition, including one dataset
row when datasets are used. A **resource** is an explicitly declared dependency
with a Test or Worker lifetime. A **worker** is the sequential runner process,
one persistent parallel worker process, or one `Runtime` invocation. These
terms are used consistently in reports and documentation.

## Definitions, not registration side effects

A test file returns one `TestDefinition` or a list of them:

```php
<?php

declare(strict_types=1);

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('an order totals its lines', function (): void {
        expect(10 + 5)->toBe(15);
    }),
];
```

A file must only declare definitions and their data. It must not create a
database, contact a service, run fixtures, emit output or execute a scenario.
Discovery wraps the `require` in an output buffer and fails when the file
produces output. This purity rule is a contract, not an enforceable security
boundary: `exit()`, fatal compile errors and out-of-memory conditions are not
catchable.

Declarations are not side effects. A namespaced fixture class, an anonymous
class inside a closure and a shared helper loaded with `require_once` are all
allowed; what matters is that nothing runs the application early. Prefer data
and closures, and keep shared fixtures in a namespaced file required once. One
constraint is real: discovery loads every test file into one process, so two
files declaring the same global class name kill the run with an uncatchable
fatal error. A namespace, or a single required file, avoids it.

Test identity is the relative file path plus the declared name:
`tests/Order/Total.test.php::an order totals its lines`. Dataset cases append
`::<case name>` or `::#<index>`. Renaming a file, a test or a named case changes
the identity used by targeting, reporting and selection.

The declaration file and line are retained as navigation metadata, together with
the callback closure's file and line range when reflection can determine them.
They are exposed in plan JSON as `declarationLocation` and in run JSON as
`definitionLocation`, together with `callbackLocation`. This metadata supports
file and line selection (`kaly-tests tests/Booking/Service.test.php:42`) but is never part of the test identity:
moving a test within its file does not rename the test. An external callback can
therefore have a callback location in another file while keeping the identity of
the declaring test file.

Final case ids must be unique across the whole plan, including across files.
For example, a dataset case named `vat` in a test named `price` and a separate
test named `price::vat` produce the same id; the planner refuses the later
definition before execution so one case cannot overwrite the other's failure
history.

Files must end in `.test.php`. Discovery walks the test directory recursively
and sorts the files.

## Cataloged and ordinary definitions

Cataloged and ordinary tests coexist in the same files. A cataloged definition
uses only the scenario identifier as its definition name; the catalog owns the
human-readable title:

```php
return [
    test('Q04', function (): void {
        // Verify the documented behavior.
    }),
    test('normalizes empty strings', function (): void {
        // Ordinary technical regression.
    }),
];
```

Do not duplicate the catalog title in `Q04`; execution identity, exact
targeting and reporting still use the file plus identifier. Dataset cases
append their usual dataset identity and inherit the catalog title in reports.
A skipped cataloged definition still counts as an implementation for catalog
completeness: the specification question is whether verification exists, while
execution reports remain responsible for whether it ran. See
[Test catalogs](catalog.md).

## Arguments and datasets

Test closure parameters are either scenario data or resources. A resource
parameter must have a required, non-nullable class type registered in
`ResourceDefinitions`; it cannot be builtin, a union/intersection type, a
nullable type, a parameter with a default value, or the DI container itself.
There is no implicit autowiring fallback.

Use `with()` for positional cases and `withNamed()` for named cases:

```php
test('totals by VAT rate', function (int $rate, int $expected): void {
    expect(100 + intdiv(100 * $rate, 100))->toBe($expected);
})
    ->with([21, 121], [0, 100])
    ->withNamed('reduced rate', ['rate' => 5, 'expected' => 105]);
```

`withDataset(iterable $cases)` accepts any iterable, including a generator. A
string key names the case, an integer key leaves it anonymous. The iterable is
consumed while definitions are loaded, before planning, so it must be data and
not a fixture: no database, no network, no files created at that point.

```php
test('formats a number', function (int $id, string $code): void {
    expect(XlsxReader::getBuiltInFormatCode($id))->toBe($code);
})->withDataset(numberFormats()); // yields 'general' => [0, 'General'], ...
```

An anonymous case is numbered by its position in the plan, so adding a case in
front of it changes its id.

Rules enforced before any resource is acquired:

- A parameter comes from the dataset in every case or in none.
- Dataset values are type-checked against the parameter type; `int` is accepted
  for `float`, `null` only for nullable types.
- A dataset value cannot target a parameter whose class is a registered
  resource. A parameter is data or a resource, never both.
- Duplicate or surplus dataset values are planning errors.

Use named dataset cases when the case name should remain stable in reports and
the run report.

## Assertions

`expect($actual)` returns a typed `Expectation`. For PSR-7 HTTP responses,
see the optional [`expectResponse()` surface](http-assertions.md), including
the strict `toHaveJson()` and the partial `toHaveJsonSubset()`. The available
methods are:

| Method | Meaning |
| --- | --- |
| `toBe($expected)` | Strict identity (`===`) |
| `toEqual($expected)` | Loose equality (`==`) |
| `toBeTrue()`, `toBeFalse()`, `toBeNull()` | Strict scalar checks |
| `toBeInstanceOf($class)` | Object and inheritance check |
| `toBeEmpty()` | Empty string, array or `Countable` |
| `toHaveCount($n)` | Array or `Countable` count |
| `toContain($needle)` | Substring or strict array membership |
| `toHaveKey($key)` | Array key existence |
| `toMatch($pattern)` | `preg_match()` on a string |
| `toStartWith($prefix)`, `toEndWith($suffix)` | String boundaries |
| `toBeGreaterThan($n)`, `toBeGreaterThanOrEqual($n)`, `toBeLessThan($n)`, `toBeLessThanOrEqual($n)` | Numeric comparison |
| `toBeString()`, `toBeInt()`, `toBeFloat()`, `toBeArray()`, `toBeBool()` | Type checks |
| `toBeFile()`, `toBeDirectory()` | Existing filesystem entry |
| `toThrow($class, messageContains: $text)` | Invoke a callable and expect an exception |

Available negations are `notToBe`, `notToEqual`, `notToBeNull`,
`notToContain`, `notToHaveKey` and `notToBeEmpty`. A negation shares the
positive type check, so `notToContain()` on an integer is an assertion error, never a
passing check.

`expect($value, 'the imported worksheet')` adds a context to every failure of
the chain. A failure also carries the calling file and line.

`toThrow()` never captures the runner's own control signals: an assertion
failure inside the callable stays a failure, and a dynamic skip stays a skip.

There is no `__call()` and no dynamically generated assertion. Assert the
smallest set of meaningful invariants and do not couple assertions to private
method names.

## External assertions

A library can own an assertion the built-in surface does not express: an
OpenAPI contract, an XML schema, a rendered snapshot. `check()` integrates it
without exposing the internal assertion counter:

```php
use Kaly\Tests\Assertion\CheckFailure;

check('the response matches the OpenAPI contract', function () use ($validator, $operation, $response): void {
    try {
        $validator->validate($operation, $response);
    } catch (\League\OpenAPIValidation\PSR7\Exception\ValidationFailed $exception) {
        throw new CheckFailure($exception->getMessage(), previous: $exception);
    }
});
```

- The check counts as one assertion, so a passing external check is not risky.
- `CheckFailure` means the check did not hold: the case is **failed**, the
  description becomes the context, and the location is the test line that
  called `check()`.
- Any other throwable is an **execution error**, not a failed assertion. A
  broken validator must not look like a rejected value.
- An `AssertionFailure` raised inside the callback (for example by `expect()`)
  traverses `check()` unchanged.

Wrap the library's validation exception in `CheckFailure` at the adapter
boundary. Do not make applications call `Assertions::increment()`.

## Skips, risky tests and filters

`->skip('reason')` marks a test as skipped. A skipped test acquires no resource
and does not run its callback. The current report lists that case as skipped; it
does not retain an earlier failure as validation memory. A complete run
containing only skipped cases can therefore exit with status `0` even though no
behavioral assertion was executed.

Use `skipIf()` to apply a precondition to multiple definitions in one file.
For example, after defining the tests in `$tests`:

```php
return \Kaly\Tests\skipIf(!extension_loaded('pdo_sqlite'), 'Requires PDO SQLite', $tests);
```

Each definition keeps its own identity and datasets. Use a static skip for an
optional prerequisite. If a resource is required, let an acquisition failure
surface as an error.

A decision that depends on an acquired resource uses the `skip()` function
inside the test body:

```php
test('supports concurrent reservations', function (Store $store): void {
    if (!$store->supportsRowLocks()) {
        skip('requires row-level locking');
    }

    // ...
});
```

`skip()` returns `never` and runs the normal cleanup. It is only interpreted in
the test body: a resource factory that calls it produces an error, so an
unavailable environment cannot be hidden behind a skip. A cleanup failure always
wins over a skip, because it can compromise the following cases. A test that
catches `Throwable` around its own body can swallow the skip; do not do that.

A test that executes no assertion is reported as **risky**. A risky test fails
the run. Do not use native PHP `assert()` as a
runner invariant or as a substitute for an assertion; the engine's checks must
work with `zend.assertions=-1`.

`--filter=REGEX` keeps cases whose id matches. A value that does not start with
a common regex delimiter (`/`, `#`, `~`, `%`, `@`, `!` or `;`) is treated as a
literal substring, so `--filter=Price` selects every case whose id contains
`Price`. `--without=TAG` excludes plans that use any listed resource tag;
`--requires=TAG` keeps only plans that use all listed tags.

## Behavior and boundaries

Use real application services where practical. Prefer a null implementation for
an irrelevant external effect and a recording implementation if the effect
itself is under test. Use small typed fakes for external HTTP or LLM calls; do
not replace the domain logic you intend to verify. Keep test data explicit and
local to the scenario. Do not rely on demo or global seeders.

A reader should find the rule under test in the test name, then the relevant
initial state, the operation, the expected result and any significant side
effect in the body. Repeated explicit setup is acceptable when it keeps each
scenario readable; do not add a helper only to shorten tests.

Cover exact boundaries with named dataset cases rather than a separate helper
or assertion vocabulary. For a deadline, test immediately before, exactly at
and immediately after it, using the smallest step the value can represent. For
an interval, test both endpoints and the neighboring intervals; a half-open
`[start, end)` range includes `start` and excludes `end`. For civil-day
arithmetic, add spring and autumn timezone transitions when the domain uses
local time:

```php
test('an invoice becomes overdue after its due instant', function (string $now, bool $overdue): void {
    $zone = new DateTimeZone('Europe/Brussels');
    $invoice = new Invoice(dueAt: new DateTimeImmutable('2026-03-31 00:00:00', $zone));

    expect($invoice->isOverdueAt(new DateTimeImmutable($now, $zone)))->toBe($overdue);
})->withDataset([
    'one second before' => ['now' => '2026-03-30 23:59:59', 'overdue' => false],
    'exactly at' => ['now' => '2026-03-31 00:00:00', 'overdue' => false],
    'one second after' => ['now' => '2026-03-31 00:00:01', 'overdue' => true],
]);

test('one civil day is not always 24 elapsed hours', function (string $start, int $hours): void {
    $from = new DateTimeImmutable($start, new DateTimeZone('Europe/Brussels'));
    $to = $from->modify('+1 day');

    expect(intdiv($to->getTimestamp() - $from->getTimestamp(), 3600))->toBe($hours);
})->withDataset([
    'spring transition' => ['start' => '2026-03-28 12:00', 'hours' => 23],
    'autumn transition' => ['start' => '2026-10-24 12:00', 'hours' => 25],
]);
```

When a behavior covers an entire civil day, derive the start and the exclusive
end independently from their civil dates. Do not derive the end from the
normalized start: local midnight may not exist. In `America/Sao_Paulo`,
2018-11-04 starts at `01:00:00-02:00` because midnight is skipped; using
`$start->modify('+1 day')` ends at `2018-11-05 01:00:00-02:00` and includes the
first hour of the next date. A regression case for that zone should expect the
half-open range `[2018-11-04 01:00:00-02:00, 2018-11-05 00:00:00-02:00)`.

## Error reporting

| Situation | Result |
| --- | --- |
| Assertion failure | `failed` case, run exit `1` |
| Any other exception from the test | `error` case with the exception class, exit `1` |
| Cleanup failure after a passed case | `error`, exit `1` |
| Planning error | reported per test, exit `1` |
| Invalid file, missing directory or invalid configuration | CLI error, exit `2` |
| A planned case without a terminal result | `MISSING`, exit `1` |
| No selected tests after `--changed` or filters | `No tests selected (<reason>).`, exit `0` |
| An inventory without any test file | `no_tests_found`, exit `1` |

See [Public API and compatibility](public-api.md) for the exact signatures and
[Resources and isolation](resources.md) for lifecycle details.
