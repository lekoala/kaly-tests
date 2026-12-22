# Writing tests

A regression test protects a behavior that matters. Prefer testing an
observable result through a real component rather than asserting private
implementation details or arbitrary call sequences.

## Terminology

A **definition** is the declarative `TestDefinition` produced by a test file,
whether the file returns it directly or declares it through a class method. A
**case** is one executable invocation of that definition, including one dataset
row when datasets are used. A **resource** is an explicitly declared dependency
with a Test or Worker lifetime. A **worker** is the sequential runner process,
one persistent parallel worker process, or one `Runtime` invocation. These
terms are used consistently in reports and documentation.

## Choosing a declaration form

Both forms share the same execution engine, datasets, resources and reports.
They differ in identity, not in power. The class form is the reference form
for durable suites; the functional form is for small, self-contained
scenarios and rapid exploration.

| Prefer the class form when... | Prefer the functional form when... |
| --- | --- |
| Symbolic identity matters (`Class::method` stable across file moves) | The scenario is small and self-contained |
| Grouping related scenarios in one type helps | You are exploring or prototyping a behavior |
| Inheritance shares an abstract contract across implementations | The file is disposable or short-lived |
| IDE navigation, refactoring and static analysis should follow the test | Closure brevity carries the intent best |
| External analysis tools should reconstruct the test graph | |

The deeper principle generalizes beyond declarations: **name what structures,
leave anonymous what is local**. A durable test, a reusable factory, a complex
dataset or cleanup deserve a named PHP symbol; a trivial transformation, an
exception assertion or a quick probe does not. Anonymous constructions are not
second-class in the engine — but anonymity should stay a deliberate choice for
local behavior, not the default for elements that have an identity in the
architecture.

## Definitions, not registration side effects

A functional test file returns one `TestDefinition` or a list of them:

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

Test identity depends on the declaration form. Functional tests are anonymous
closures, so their identity is the relative file path plus the declared name:
`tests/Order/Total.test.php::an order totals its lines`. Class-based tests are
named PHP symbols, so their canonical identity is the fully qualified executing
class and method, without any file component:
`App\Tests\AppointmentTest::testInvalidDuration`. For both forms, dataset
cases append `::<case name>` or `::#<index>`. Renaming a file, a functional
test, a class, a method or a named case changes the identity used by targeting,
reporting and selection. The final text report groups class-based cases under
the executing class and hides a conventional camel-case `test` prefix in method
labels; this is display formatting only and never changes those identities.

Three distinct dimensions are kept separate for class-based tests:

- the *execution identity* is the concrete executed `Class::method`, canonical
  and unique per case;
- the *declaration identity* is the class that actually declares the method:
  for an inherited method it differs from the executing class and is exposed as
  `declaringClass` in the instrumentation metadata;
- the *source location* is the file and line where the method is declared. It
  is navigation metadata, never a component of the identity.

The declaration file and line are retained as navigation metadata, together with
the callback or method file and line range when reflection can determine them.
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

Files end in `.test.php` for functional definitions or in `*Test.php` for
class-based definitions. Discovery walks the test directory recursively and
sorts the files.

## Class-based definitions

The object form is the reference form for durable suites: named PHP symbols,
shared domain helpers, abstract contract classes, IDE navigation and external
analysability come with it. At its lightest, a test is an ordinary PHP method
recognized by an explicit convention — no inheritance required: a file ending
in `*Test.php` declares a plain class whose `#[Test]` methods become
definitions:

```php
<?php

declare(strict_types=1);

use Kaly\Tests\Test;

use function Kaly\Tests\expect;

final class AppointmentTest
{
    #[Test]
    public function invalidDuration(): void
    {
        expect(fn () => new Appointment(start: 10, end: 9))
            ->toThrow(InvalidArgumentException::class);
    }
}
```

Extending `TestCase` instead enables the `test*` method convention, so
methods need no attribute; it also marks the intent where a team prefers
inheritance as the discovery signal:

```php
<?php

declare(strict_types=1);

use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class AppointmentTest extends TestCase
{
    public function testInvalidDuration(): void
    {
        expect(fn () => new Appointment(start: 10, end: 9))
            ->toThrow(InvalidArgumentException::class);
    }
}
```

Both discovery forms are exactly equivalent at runtime — same instance per
scenario, datasets, resources and execution model — and can be mixed freely
across files.

`#[Test]` marks a method whose name does not start with `test` and may give the
scenario an explicit name. `#[Dataset]` declares rows in the same shape as
`withDataset()`: a string key names the case, an integer key leaves it
anonymous. Attribute arguments are compile-time data, not fixture acquisition.

```php
use Kaly\Tests\Dataset;
use Kaly\Tests\Test;

final class AppointmentTest extends TestCase
{
    #[Test('an appointment cannot end before it starts')]
    #[Dataset([
        'before start' => [10, 9],
        'same instant' => [10, 10],
    ])]
    public function invalidDuration(int $start, int $end): void
    {
        expect(fn () => new Appointment(start: $start, end: $end))
            ->toThrow(InvalidArgumentException::class);
    }
}
```

The display name defaults to `Class::method` and a custom `#[Test]` name
replaces it. Display names are description metadata: they never participate in
the identity, so two methods whose display names collide cannot collide in
identity, and `--filter` matches both case identities and display names so a
custom scenario text remains selectable. Plan, run and catalog JSON expose
`declarationKind`, `class`, `declaringClass`, `method` and `name` as
instrumentation metadata, so tooling does not need to parse the textual
identity to distinguish a closure from a class-based method, nor resolve the
inheritance chain itself.

Only the attributed methods of a plain class become definitions. Both forms
share everything else: instance per scenario, parameterless construction,
datasets, `#[Skip]` and the same execution model. A class without any
`#[Test]` method and without the inheritance contract is ordinary support
code, never a test class.

Resources are still declared as typed method parameters. There is no container
injection, constructor injection or hidden application boot:

```php
final class AppointmentTest extends TestCase
{
    public function testCancellation(AppointmentService $appointments): void
    {
        // Arrange, act and expect.
    }
}
```

A fresh test-class instance is created for every executed case, including every
dataset row. Discovery and planning inspect the class and method signatures
without instantiating the class. A constructor with a required parameter is a
planning error; keep constructors trivial and put composition in the method
signature. Construction is setup, not the test body: constructor assertions do
not satisfy the assertion requirement for a risky test, and `skip()` during
construction is an error rather than a skipped case. Static properties remain
ordinary PHP static state and are not an isolation mechanism.

Test methods may be inherited. An abstract contract can be kept in the same
file as its concrete implementation, or shared through a support file that does
not follow the `*Test.php` convention, for example
`tests/Support/CacheContractTestCase.php`:

```php
abstract class CacheContractTestCase extends TestCase
{
    abstract protected function createCache(): CacheInterface;

    public function testStoredValueCanBeRetrieved(): void
    {
        $cache = $this->createCache();
        $cache->set('foo', 'bar');

        expect($cache->get('foo'))->toBe('bar');
    }
}
```

Make that support class available through the project autoloader, or require it
explicitly at the top of the implementation file:

```php
require_once __DIR__ . '/Support/CacheContractTestCase.php';

final class MemoryCacheTest extends CacheContractTestCase
{
    // ...
}
```

Kaly Tests does not scan arbitrary support files to guess parent classes.
Class-based test files themselves are loaded with `require_once`, so a file
already loaded by Composer or a project bootstrap is inspected rather than
redeclared. Workers use the same bootstrap and implementation files, which
keeps isolated and parallel reconstruction explicit.

A shared test parent must not be declared in another `*Test.php` file. That
file is itself a unit of discovery, selection and worker reconstruction, so a
cross-file parent would make those boundaries misleading; discovery rejects
it. An abstract-only `*Test.php` file is rejected for the same reason. A change
to a support contract under the test inventory is conservatively treated like
other test support by `--changed`: without a narrower explicit map, it widens
to a full run instead of trying to infer a complete PHP inheritance graph.

A candidate method must be public and non-static. A concrete class without any
test method is a discovery error. `#[Skip('reason')]` statically skips one
method or every method declared by the concrete class carrying it. Assertions
are intentionally identical in both forms: use `expect()` and the specialized
expectation functions; `TestCase` intentionally has no assertion or setup API.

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

Test closure or method parameters are either scenario data or resources. A resource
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

`expect($actual)` returns a typed `Expectation<TActual>`. The covariant
template is static-analysis metadata for the expected value. Every assertion
method returns the same instance, so a supporting analyzer preserves that type
when the expectation is assigned to a variable or chained. Positive type
assertions publish intersection postconditions:
`toBeString()` narrows the continuing chain to `Expectation<string>`, while
`toBeInstanceOf()` narrows it through the target object type. These
postconditions preserve a more precise input type when one is already known.
This metadata narrows only the expectation object and its continuing chain: it
does not mutate the value and does not narrow the original `$actual` variable
after the statement. Strict identity and loose equality, behavioral
preconditions and negative forms do not currently publish a positive type;
`notToBeNull()` cannot currently subtract `null` from an arbitrary static
union. Runtime behavior is unchanged.

`value()` is the terminal accessor for the encapsulated value. It performs no
assertion and returns `TActual`, so a supporting analyzer propagates the type
established by the chain:

```php
$appointment = expect($repository->find($id))
    ->toBeInstanceOf(Appointment::class)
    ->value();

$appointment->cancel();
```

The source expression is evaluated once, while assigning the result of
`value()` gives the narrowed type to the new variable. Without `value()`, the
metadata still does not narrow the original variable passed to `expect()`. For
PSR-7 HTTP responses, see the optional
[`expectResponse()` surface](http-assertions.md), including the strict
`toHaveJson()` and the partial `toHaveJsonSubset()`. The available methods are:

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
| `value()` | Return the encapsulated value without performing an assertion |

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

## Guaranteed conditions

`expect()` verifies a property of a value. `ensure()` guarantees a plain PHP
predicate the remainder of the test relies on, using the vocabulary of the
language instead of a fluent matcher:

```php
$appointment = $repository->find($id);

ensure($appointment instanceof Appointment);

expect($appointment->status)->toBe(Status::Confirmed);
expect($appointment->duration())->toBe(30);
```

Supporting analyzers narrow the variables used in the condition after the
call, exactly as they do for a native `assert()` — including `instanceof`,
`!== null`, `is_string()`, `isset()`, unions and conjunctions. Unlike
`assert()`, the guarantee is always enforced identically: it counts as one
assertion under every `zend.assertions` setting, and a false condition is a
failed assertion pointing at the calling test line. The optional message
replaces the default reason:

```php
ensure($response->isSuccessful(), 'Booking must succeed');
```

Use `expect()->...->value()` when the validated value itself is what the test
needs typed; use `ensure()` when the test simply requires a condition to hold
before continuing. A condition that determines whether the test applies at
all is a skip, not a guarantee.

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
